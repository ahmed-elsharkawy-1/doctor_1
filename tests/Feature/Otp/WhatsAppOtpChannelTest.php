<?php

namespace Tests\Feature\Otp;

use App\Enums\OtpChannel;
use App\Exceptions\ApiException;
use App\Models\Clinic;
use App\Models\OtpAlarm;
use App\Models\OtpSendAttempt;
use App\Models\PhoneVerification;
use App\Services\Messaging\DeliveryReceipts;
use App\Services\Messaging\OtpSender;
use App\Services\V1\Patients\PhoneVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithClinic;
use Tests\Support\RecordingOtpSender;
use Tests\TestCase;

/**
 * Codes by the WhatsApp authentication template: what reaches Meta, what
 * happens when Meta refuses, and that the code is written down nowhere.
 */
class WhatsAppOtpChannelTest extends TestCase
{
    use InteractsWithClinic, RefreshDatabase;

    private const ENDPOINT = 'https://graph.facebook.com/v25.0/PHONE_ID/messages';

    private const PHONE = '01012225521';

    private const E164 = '+201012225521';

    private RecordingOtpSender $sms;

    /** @var list<string> every log line written during the test, with its context */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00', 'Africa/Cairo'));

        $this->setUpClinic();

        $this->sms = new RecordingOtpSender;
        $this->app->instance(OtpSender::class, $this->sms);

        config([
            'clinic.messaging.driver' => 'cloud_api',
            'services.whatsapp.token' => 'test-token',
            'services.whatsapp.phone_number_id' => 'PHONE_ID',
            'services.whatsapp.api_version' => 'v25.0',
            'services.whatsapp.app_secret' => 'secret',
            'clinic.self_booking.otp.channels.active' => 'whatsapp',
            'clinic.self_booking.otp.channels.sms_enabled' => true,
            'clinic.self_booking.otp.channels.whatsapp_enabled' => true,
            'clinic.self_booking.otp.channels.fallback' => false,
        ]);

        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logged[] = $event->message.' '.json_encode($event->context, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_code_goes_in_the_body_and_the_url_button_of_the_approved_template(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['messages' => [['id' => 'wamid.ABC']]])]);

        $verification = $this->service()->request($this->clinic, self::PHONE);

        $code = null;

        Http::assertSent(function (Request $request) use (&$code): bool {
            $code = $request['template']['components'][0]['parameters'][0]['text'] ?? null;

            $this->assertSame('Bearer test-token', $request->header('Authorization')[0]);
            $this->assertSame([
                'messaging_product' => 'whatsapp',
                'to' => '201012225521',
                'type' => 'template',
                'template' => [
                    'name' => 'activation_verification',
                    'language' => ['code' => 'ar'],
                    'components' => [
                        ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $code]]],
                        ['type' => 'button', 'sub_type' => 'url', 'index' => '0',
                            'parameters' => [['type' => 'text', 'text' => $code]]],
                    ],
                ],
            ], $request->data());

            return $request->url() === self::ENDPOINT;
        });

        $this->assertMatchesRegularExpression('/^\d{4}$/', (string) $code);
        $this->assertSame([], $this->sms->sent);

        $verification->refresh();
        $this->assertSame(OtpChannel::WHATSAPP, $verification->channel);
        $this->assertFalse($verification->fell_back);
        $this->assertNotNull($verification->sent_at);

        $this->assertDatabaseHas('otp_send_attempts', [
            'phone_verification_id' => $verification->id,
            'phone' => self::E164,
            'channel' => 'whatsapp',
            'provider_message_id' => 'wamid.ABC',
            'status' => 'sent',
            'fallback_used' => false,
        ]);

        // And the code it sent is the one that verifies.
        $this->service()->verify($this->clinic, self::PHONE, (string) $code);
        $this->assertNotNull($verification->fresh()->verified_at);
    }

    public function test_the_template_name_comes_from_config(): void
    {
        config(['clinic.self_booking.otp.whatsapp_template' => 'another_auth_template']);
        Http::fake([self::ENDPOINT => Http::response(['messages' => [['id' => 'wamid.1']]])]);

        $this->service()->request($this->clinic, self::PHONE);

        Http::assertSent(fn (Request $request): bool => $request['template']['name'] === 'another_auth_template');
    }

    /** @return array<string, array{int}> */
    public static function metaErrors(): array
    {
        return [
            'generic' => [131000],
            'access denied' => [131005],
            'missing button parameter' => [131008],
            'undeliverable' => [131026],
            'template param format' => [132001],
        ];
    }

    /** @dataProvider metaErrors */
    public function test_a_meta_refusal_falls_back_to_sms_when_allowed(int $metaCode): void
    {
        config(['clinic.self_booking.otp.channels.fallback' => true]);
        Http::fake([self::ENDPOINT => Http::response(
            ['error' => ['message' => 'Refused', 'code' => $metaCode]], 400,
        )]);

        $verification = $this->service()->request($this->clinic, self::PHONE)->refresh();

        // The SMS got the very code that is stored.
        $this->assertCount(1, $this->sms->sent);
        $this->service()->verify($this->clinic, self::PHONE, $this->sms->lastCode());

        $this->assertSame(OtpChannel::SMS, $verification->channel);
        $this->assertTrue($verification->fell_back);

        $attempts = OtpSendAttempt::orderBy('id')->get();
        $this->assertCount(2, $attempts);
        $this->assertSame(['whatsapp', 'failed', (string) $metaCode, false], [
            $attempts[0]->channel->value, $attempts[0]->status, $attempts[0]->error_code, $attempts[0]->fallback_used,
        ]);
        $this->assertSame(['sms', 'sent', true], [
            $attempts[1]->channel->value, $attempts[1]->status, $attempts[1]->fallback_used,
        ]);

        $this->assertCodeNowhere($this->sms->lastCode());
    }

    public function test_an_http_failure_falls_back_too(): void
    {
        config(['clinic.self_booking.otp.channels.fallback' => true]);
        Http::fake([self::ENDPOINT => Http::response('', 503)]);

        $verification = $this->service()->request($this->clinic, self::PHONE)->refresh();

        $this->assertSame(OtpChannel::SMS, $verification->channel);
        $this->assertDatabaseHas('otp_send_attempts', ['channel' => 'whatsapp', 'status' => 'failed', 'error_code' => '503']);
    }

    public function test_an_sms_failure_falls_back_to_whatsapp(): void
    {
        config([
            'clinic.self_booking.otp.channels.active' => 'sms',
            'clinic.self_booking.otp.channels.fallback' => true,
        ]);
        $this->app->instance(OtpSender::class, new class implements OtpSender
        {
            public function send(Clinic $clinic, string $phone, string $code, string $reference): void
            {
                throw new \RuntimeException('ZADX has no credits left to send this code (402).');
            }
        });
        Http::fake([self::ENDPOINT => Http::response(['messages' => [['id' => 'wamid.FB']]])]);

        $verification = $this->service()->request($this->clinic, self::PHONE)->refresh();

        $this->assertSame(OtpChannel::WHATSAPP, $verification->channel);
        $this->assertTrue($verification->fell_back);
        $this->assertDatabaseHas('otp_send_attempts', ['channel' => 'sms', 'status' => 'failed']);
        $this->assertDatabaseHas('otp_send_attempts', ['channel' => 'whatsapp', 'status' => 'sent', 'fallback_used' => true]);
    }

    public function test_without_the_fallback_a_refusal_is_the_usual_error(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['error' => ['message' => 'Refused', 'code' => 131008]], 400)]);

        try {
            $this->service()->request($this->clinic, self::PHONE);
            $this->fail('A refused code must be reported to the patient.');
        } catch (ApiException $e) {
            $this->assertSame(503, $e->httpStatus);
        }

        $this->assertSame([], $this->sms->sent);
        $this->assertSame(1, OtpSendAttempt::count());
    }

    public function test_the_fallback_needs_sms_enabled(): void
    {
        config([
            'clinic.self_booking.otp.channels.fallback' => true,
            'clinic.self_booking.otp.channels.sms_enabled' => false,
        ]);
        Http::fake([self::ENDPOINT => Http::response(['error' => ['message' => 'Refused', 'code' => 131000]], 400)]);

        $this->expectException(ApiException::class);

        try {
            $this->service()->request($this->clinic, self::PHONE);
        } finally {
            $this->assertSame([], $this->sms->sent);
        }
    }

    public function test_a_timeout_does_not_fall_back_because_the_code_may_have_arrived(): void
    {
        config(['clinic.self_booking.otp.channels.fallback' => true]);
        Http::fake([self::ENDPOINT => fn () => throw new ConnectionException(
            'cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received',
        )]);

        try {
            $this->service()->request($this->clinic, self::PHONE);
            $this->fail('A timed-out code is reported, not sent twice.');
        } catch (ApiException $e) {
            $this->assertSame(503, $e->httpStatus);
        }

        $this->assertSame([], $this->sms->sent);
        $this->assertDatabaseHas('otp_send_attempts', ['channel' => 'whatsapp', 'status' => 'failed']);
        $this->assertDatabaseMissing('otp_send_attempts', ['channel' => 'sms']);
    }

    public function test_a_timeout_whose_message_holds_the_code_still_does_not_fall_back(): void
    {
        config([
            'clinic.self_booking.otp.channels.fallback' => true,
            'clinic.self_booking.otp.fixed_code' => '5001',
        ]);
        Http::fake([self::ENDPOINT => fn () => throw new ConnectionException(
            'cURL error 28: Operation timed out after 5001 milliseconds with 0 bytes received',
        )]);

        try {
            $this->service()->request($this->clinic, self::PHONE);
            $this->fail('A timed-out code is reported, not sent twice.');
        } catch (ApiException) {
        }

        $this->assertSame([], $this->sms->sent);
        $this->assertSame(
            'cURL error 28: Operation timed out after [code] milliseconds with 0 bytes received',
            OtpSendAttempt::sole()->error,
        );
    }

    public function test_only_the_code_itself_is_masked_in_a_stored_error(): void
    {
        config(['clinic.self_booking.otp.fixed_code' => '1310']);
        Http::fake([self::ENDPOINT => Http::response(
            ['error' => ['message' => '(#131026) Message undeliverable; parameter 1310', 'code' => 131026]], 400,
        )]);

        try {
            $this->service()->request($this->clinic, self::PHONE);
        } catch (ApiException) {
        }

        $this->assertSame('(#131026) Message undeliverable; parameter [code]', OtpSendAttempt::sole()->error);
    }

    public function test_a_receipt_that_beats_the_attempt_row_is_applied_once_it_is_saved(): void
    {
        $this->webhook('wamid.EARLY', 'failed', 131026);
        $this->assertSame(0, OtpSendAttempt::count());

        Http::fake([self::ENDPOINT => Http::response(['messages' => [['id' => 'wamid.EARLY']]])]);
        $this->service()->request($this->clinic, self::PHONE);

        $this->assertDatabaseHas('otp_send_attempts', [
            'provider_message_id' => 'wamid.EARLY', 'status' => 'failed', 'error_code' => '131026',
        ]);
    }

    public function test_a_later_delivered_receipt_does_not_hide_a_parked_failure(): void
    {
        $this->webhook('wamid.EARLY', 'failed', 131026);
        $this->webhook('wamid.EARLY', 'delivered');

        Http::fake([self::ENDPOINT => Http::response(['messages' => [['id' => 'wamid.EARLY']]])]);
        $this->service()->request($this->clinic, self::PHONE);

        $this->assertSame('failed', OtpSendAttempt::sole()->status);
    }

    public function test_a_receipt_parked_while_the_sender_saves_is_not_lost(): void
    {
        // The race: the webhook looks for the attempt, finds none, and the
        // sender saves the attempt and looks for a parked receipt before the
        // webhook parks it. Played here by saving the attempt right after the
        // webhook's first lookup.
        $saved = false;
        DB::listen(function ($query) use (&$saved): void {
            if ($saved || ! str_contains($query->sql, 'otp_send_attempts') || ! str_starts_with(strtolower($query->sql), 'select')) {
                return;
            }

            $saved = true;
            OtpSendAttempt::create([
                'phone' => self::E164,
                'channel' => OtpChannel::WHATSAPP,
                'status' => OtpSendAttempt::SENT,
                'provider_message_id' => 'wamid.RACE',
            ]);
            app(DeliveryReceipts::class)->applyParkedOtp('wamid.RACE');
        });

        $this->webhook('wamid.RACE', 'failed', 131026);

        $this->assertTrue($saved);
        $this->assertDatabaseHas('otp_send_attempts', [
            'provider_message_id' => 'wamid.RACE', 'status' => 'failed', 'error_code' => '131026',
        ]);
    }

    /** @dataProvider gatewayTimeouts */
    public function test_a_gateway_timeout_does_not_fall_back_either(int $status): void
    {
        config(['clinic.self_booking.otp.channels.fallback' => true]);
        Http::fake([self::ENDPOINT => Http::response(['error' => ['message' => 'Gateway timeout']], $status)]);

        try {
            $this->service()->request($this->clinic, self::PHONE);
            $this->fail('A gateway timeout is reported, not sent twice.');
        } catch (ApiException) {
        }

        $this->assertSame([], $this->sms->sent);
        $this->assertDatabaseMissing('otp_send_attempts', ['channel' => 'sms']);
    }

    /** @return array<string, array{int}> */
    public static function gatewayTimeouts(): array
    {
        return ['408' => [408], '504' => [504], '524' => [524]];
    }

    public function test_a_webhook_failure_that_quotes_the_code_is_stored_without_it(): void
    {
        config(['clinic.self_booking.otp.fixed_code' => '4821']);
        Http::fake([self::ENDPOINT => Http::response(['messages' => [['id' => 'wamid.ECHO']]])]);
        $this->service()->request($this->clinic, self::PHONE);

        $body = json_encode(['entry' => [['changes' => [['value' => ['statuses' => [[
            'id' => 'wamid.ECHO',
            'status' => 'failed',
            'timestamp' => (string) Carbon::now()->timestamp,
            'errors' => [[
                'code' => 131008,
                'title' => 'Required parameter is missing',
                'error_data' => ['details' => 'Parameter value 4821 at index 0 is invalid'],
            ]],
        ]]]]]]]]);

        $this->call('POST', '/webhooks/whatsapp', [], [], [], $this->transformHeadersToServerVars([
            'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, 'secret'),
            'Content-Type' => 'application/json',
        ]), $body)->assertOk();

        $this->assertSame(
            '131008 — Required parameter is missing — Parameter value [code] at index 0 is invalid',
            OtpSendAttempt::sole()->error,
        );
        $this->assertCodeNowhere('4821');
    }

    public function test_a_refused_connection_still_falls_back(): void
    {
        config(['clinic.self_booking.otp.channels.fallback' => true]);
        Http::fake([self::ENDPOINT => fn () => throw new ConnectionException(
            'cURL error 7: Failed to connect to graph.facebook.com port 443: Connection refused',
        )]);

        $verification = $this->service()->request($this->clinic, self::PHONE)->refresh();

        $this->assertSame(OtpChannel::SMS, $verification->channel);
        $this->assertCount(1, $this->sms->sent);
    }

    public function test_whatsapp_does_not_fall_back_to_sms_while_sms_is_down(): void
    {
        config([
            'clinic.self_booking.otp.channels.active' => 'sms',
            'clinic.self_booking.otp.channels.fallback' => true,
        ]);
        OtpAlarm::create([
            'channel' => OtpChannel::SMS, 'started_at' => Carbon::now()->subHour(),
            'codes' => 5, 'phones' => 3, 'refused' => 0,
        ]);
        Http::fake([self::ENDPOINT => Http::response(['error' => ['message' => 'Refused', 'code' => 131000]], 400)]);

        $this->expectException(ApiException::class);

        try {
            $this->service()->request($this->clinic, self::PHONE);
        } finally {
            $this->assertSame([], $this->sms->sent);
            $this->assertDatabaseHas('phone_verifications', ['channel' => 'whatsapp']);
        }
    }

    public function test_the_code_is_in_no_log_and_no_table_even_when_meta_echoes_it(): void
    {
        config(['clinic.self_booking.otp.channels.fallback' => true]);

        // A refusal that quotes the parameter back.
        Http::fake(function (Request $request) {
            $code = $request['template']['components'][0]['parameters'][0]['text'];

            return Http::response(['error' => ['message' => "Invalid parameter {$code}", 'code' => 132001]], 400);
        });

        $this->service()->request($this->clinic, self::PHONE);

        $this->assertNotSame([], $this->logged, 'The fallback is expected to log the WhatsApp failure.');
        $this->assertCodeNowhere($this->sms->lastCode());
    }

    public function test_a_failed_status_from_the_webhook_lands_on_the_otp_attempt(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['messages' => [['id' => 'wamid.LATE']]])]);
        $this->service()->request($this->clinic, self::PHONE);

        $body = json_encode(['entry' => [['changes' => [['value' => ['statuses' => [[
            'id' => 'wamid.LATE',
            'status' => 'failed',
            'timestamp' => (string) Carbon::now()->timestamp,
            'errors' => [['code' => 131026, 'title' => 'Message undeliverable']],
        ]]]]]]]]);

        $this->call('POST', '/webhooks/whatsapp', [], [], [], $this->transformHeadersToServerVars([
            'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, 'secret'),
            'Content-Type' => 'application/json',
        ]), $body)->assertOk();

        $this->assertDatabaseHas('otp_send_attempts', [
            'provider_message_id' => 'wamid.LATE',
            'status' => 'failed',
            'error_code' => '131026',
        ]);
    }

    private function webhook(string $wamid, string $state, ?int $error = null): void
    {
        $body = json_encode(['entry' => [['changes' => [['value' => ['statuses' => [array_filter([
            'id' => $wamid,
            'status' => $state,
            'timestamp' => (string) Carbon::now()->timestamp,
            'errors' => $error === null ? null : [['code' => $error, 'title' => 'Message undeliverable']],
        ])]]]]]]]);

        $this->call('POST', '/webhooks/whatsapp', [], [], [], $this->transformHeadersToServerVars([
            'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, 'secret'),
            'Content-Type' => 'application/json',
        ]), $body)->assertOk();
    }

    private function assertCodeNowhere(string $code): void
    {
        foreach ($this->logged as $line) {
            $this->assertStringNotContainsString($code, $line, 'The code was written to the log.');
        }

        foreach (OtpSendAttempt::all() as $attempt) {
            $this->assertStringNotContainsString($code, json_encode($attempt->getAttributes()));
        }

        $this->assertFalse(
            PhoneVerification::query()->where('code_hash', $code)->exists(),
            'The code was stored in plain text.',
        );
    }

    private function service(): PhoneVerificationService
    {
        return app(PhoneVerificationService::class);
    }
}
