<?php

namespace Tests\Feature\Otp;

use App\Enums\ApiErrorCode;
use App\Enums\DayOfWeek;
use App\Enums\OtpChannel;
use App\Exceptions\ApiException;
use App\Livewire\Patient\BookVisit;
use App\Models\Clinic;
use App\Models\OtpAlarm;
use App\Models\OtpSendAttempt;
use App\Services\Messaging\OtpSender;
use App\Services\V1\Booking\PatientBookingService;
use App\Services\V1\Patients\PhoneVerificationService;
use Database\Seeders\MessageTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\InteractsWithClinic;
use Tests\Support\RecordingOtpSender;
use Tests\TestCase;

/**
 * What the patient sees on the code screen, the resend through the other
 * channel, and the rules that hold on both channels.
 */
class OtpResendChannelTest extends TestCase
{
    use InteractsWithClinic, RefreshDatabase;

    private const DAY = '2026-09-03';

    private const PHONE = '01012225521';

    private const ENDPOINT = 'https://graph.facebook.com/v25.0/PHONE_ID/messages';

    private RecordingOtpSender $sms;

    /** @var list<string> codes sent by WhatsApp, in order */
    private array $whatsapp = [];

    /** Meta's refusal for the next WhatsApp sends, or null to accept them. */
    private ?array $whatsappError = null;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse(self::DAY.' 08:00:00', 'Africa/Cairo'));

        $this->setUpClinic();
        $this->seed(MessageTemplateSeeder::class);

        $this->clinic->update([
            'slug' => 'dr-sara',
            'phone' => '01001234500',
            'self_booking_enabled' => true,
            'booking_window_days' => 7,
            'patient_booking_window_days' => 3,
        ]);

        $schedule = $this->clinic->scheduleFor(DayOfWeek::fromDate(Carbon::parse(self::DAY)));
        $schedule->update(['is_open' => true]);

        if ($schedule->periods()->count() === 0) {
            $schedule->periods()->create(['start_time' => '09:00', 'end_time' => '13:00']);
        }

        $this->sms = new RecordingOtpSender;
        $this->app->instance(OtpSender::class, $this->sms);

        config([
            'clinic.self_booking.require_otp' => true,
            'clinic.messaging.driver' => 'cloud_api',
            'services.whatsapp.token' => 't',
            'services.whatsapp.phone_number_id' => 'PHONE_ID',
            'services.whatsapp.api_version' => 'v25.0',
            'clinic.self_booking.otp.channels.active' => 'whatsapp',
            'clinic.self_booking.otp.channels.sms_enabled' => true,
            'clinic.self_booking.otp.channels.whatsapp_enabled' => true,
            'clinic.self_booking.otp.channels.fallback' => true,
        ]);

        $this->whatsAppAccepts();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_code_screen_names_the_channel_the_code_went_on(): void
    {
        $this->codeScreen()
            ->assertSee(__('patient.otp.sent_on.whatsapp'))
            ->assertSet('notice', __('patient.otp.sent'));

        config(['clinic.self_booking.otp.channels.active' => 'sms']);

        $this->codeScreen('01012225599')->assertSee(__('patient.otp.sent_on.sms'));
    }

    public function test_a_whatsapp_failure_is_explained_when_the_code_went_by_sms(): void
    {
        $this->whatsappError = ['message' => 'Undeliverable', 'code' => 131026];

        $this->codeScreen()
            ->assertSet('failed', false)
            ->assertSet('notice', __('patient.otp.fell_back_to.sms'))
            ->assertSee(__('patient.otp.sent_on.sms'));

        $this->assertCount(1, $this->sms->sent);
    }

    public function test_the_other_channel_is_offered_with_the_fallback_on(): void
    {
        $page = $this->codeScreen()
            ->assertSee(__('patient.otp.switch_to.sms'))
            ->assertViewHas('switchChannel', OtpChannel::SMS)
            ->assertViewHas('switchInSeconds', 60);

        Carbon::setTestNow(Carbon::now()->addSeconds(45));

        $page->call('$refresh')->assertViewHas('switchInSeconds', 15);
    }

    public function test_sms_is_not_offered_while_sms_is_down(): void
    {
        OtpAlarm::create([
            'channel' => OtpChannel::SMS, 'started_at' => Carbon::now()->subHour(),
            'codes' => 5, 'phones' => 3, 'refused' => 0,
        ]);

        $page = $this->codeScreen()
            ->assertSee(__('patient.otp.sent_on.whatsapp'))
            ->assertDontSee(__('patient.otp.switch_to.sms'))
            ->assertViewHas('switchChannel', null);

        // Asking for it anyway keeps the code on WhatsApp.
        Carbon::setTestNow(Carbon::now()->addSeconds(61));
        $page->call('resendCode', 'sms')->assertSet('failed', false);

        $this->assertSame([], $this->sms->sent);
        $this->assertCount(2, $this->whatsapp);
    }

    public function test_the_switch_countdown_starts_again_for_each_new_code(): void
    {
        config(['clinic.self_booking.otp.channels.active' => 'sms']);
        $page = $this->codeScreen();
        $first = $page->viewData('codeId');

        Carbon::setTestNow(Carbon::now()->addSeconds(61));
        $page->call('$refresh')->assertViewHas('switchInSeconds', 0);

        $page->call('resendCode')
            ->assertSet('failed', false)
            ->assertViewHas('switchInSeconds', 60);

        $this->assertNotSame($first, $page->viewData('codeId'));
        $this->assertStringContainsString('wire:key="switch-channel-'.$page->viewData('codeId').'"', $page->html());
    }

    public function test_after_a_fallback_the_failed_channel_is_not_offered(): void
    {
        $this->whatsappError = ['message' => 'Template parameter missing', 'code' => 131008];

        $this->codeScreen()
            ->assertSet('notice', __('patient.otp.fell_back_to.sms'))
            ->assertViewHas('switchChannel', null)
            ->assertDontSee(__('patient.otp.switch_to.whatsapp'));

        // Asked for anyway, it is a normal resend.
        Carbon::setTestNow(Carbon::now()->addSeconds(61));
        app(PatientBookingService::class)->resendCode($this->clinic, self::PHONE, null, OtpChannel::WHATSAPP);
        $this->assertCount(2, $this->sms->sent);
    }

    public function test_a_code_that_never_went_out_is_not_called_sent(): void
    {
        $page = $this->codeScreen()->assertSee(__('patient.otp.sent_on.whatsapp'));

        // Both channels refuse the resend.
        $this->whatsappError = ['message' => 'Refused', 'code' => 131000];
        $this->app->instance(OtpSender::class, new class implements OtpSender
        {
            public function send(Clinic $clinic, string $phone, string $code, string $reference): void
            {
                throw new \RuntimeException('ZADX is down.');
            }
        });

        Carbon::setTestNow(Carbon::now()->addSeconds(61));

        $page->call('resendCode')
            ->assertSet('failed', true)
            ->assertSet('notice', __('patient.otp.send_failed'))
            ->assertDontSee(__('patient.otp.sent_on.whatsapp'))
            ->assertDontSee(__('patient.otp.sent_on.sms'))
            ->assertViewHas('codeSentOn', null);
    }

    public function test_the_other_channel_is_offered_without_the_automatic_fallback(): void
    {
        config(['clinic.self_booking.otp.channels.fallback' => false]);

        $this->codeScreen()
            ->assertSee(__('patient.otp.switch_to.sms'))
            ->assertViewHas('switchChannel', OtpChannel::SMS);
    }

    public function test_no_other_channel_when_the_admin_turned_it_off(): void
    {
        config(['clinic.self_booking.otp.channels.sms_enabled' => false]);

        $this->codeScreen()
            ->assertDontSee(__('patient.otp.switch_to.sms'))
            ->assertViewHas('switchChannel', null);
    }

    public function test_the_switch_waits_for_the_cooldown_then_sends_a_new_code_by_sms(): void
    {
        $page = $this->codeScreen();
        $whatsAppCode = end($this->whatsapp);

        $page->call('resendCode', 'sms')
            ->assertSet('failed', true)
            ->assertSet('notice', __('patient.otp.cooldown', ['seconds' => 60]));
        $this->assertSame([], $this->sms->sent);

        Carbon::setTestNow(Carbon::now()->addSeconds(61));

        $page->call('resendCode', 'sms')
            ->assertSet('failed', false)
            ->assertSee(__('patient.otp.sent_on.sms'))
            ->assertSee(__('patient.otp.switch_to.whatsapp'));

        $this->assertCount(1, $this->sms->sent);

        // The WhatsApp code is dead; only the SMS one verifies.
        $this->assertVerifyRefused($whatsAppCode, ApiErrorCode::OTP_INVALID);

        app(PhoneVerificationService::class)->verify($this->clinic, self::PHONE, $this->sms->lastCode());
    }

    public function test_a_switch_the_admin_does_not_allow_uses_the_normal_channel(): void
    {
        config(['clinic.self_booking.otp.channels.sms_enabled' => false]);
        $this->codeScreen();

        Carbon::setTestNow(Carbon::now()->addSeconds(61));

        app(PatientBookingService::class)->resendCode($this->clinic, self::PHONE, null, OtpChannel::SMS);

        $this->assertSame([], $this->sms->sent);
        $this->assertCount(2, $this->whatsapp);
    }

    public function test_with_both_channels_on_the_patient_picks_one_and_the_admins_is_picked_first(): void
    {
        $page = Livewire::test(BookVisit::class, ['slug' => $this->clinic->slug])
            ->call('start')
            ->assertViewHas('otpChoices', [OtpChannel::WHATSAPP, OtpChannel::SMS])
            ->assertViewHas('otpPicked', OtpChannel::WHATSAPP)
            ->assertSeeHtml('data-otp-choices')
            ->assertSee(__('booking.self_booking.otp_via_label'));

        $page->set('otpVia', 'sms')
            ->assertViewHas('otpPicked', OtpChannel::SMS)
            ->set('name', 'فاطمة عبد الرحمن')
            ->set('phone', self::PHONE)
            ->call('sendCode')
            ->assertSet('step', 3)
            ->assertSee(__('patient.otp.sent_on.sms'))
            ->assertSee(__('patient.otp.switch_to.whatsapp'));

        $this->assertCount(1, $this->sms->sent);
        $this->assertSame([], $this->whatsapp);
    }

    public function test_with_one_channel_on_there_is_nothing_to_pick(): void
    {
        config(['clinic.self_booking.otp.channels.whatsapp_enabled' => false]);

        Livewire::test(BookVisit::class, ['slug' => $this->clinic->slug])
            ->call('start')
            ->assertViewHas('otpChoices', [OtpChannel::SMS])
            ->assertDontSeeHtml('data-otp-choices')
            // A hand-edited pick of the channel that is off.
            ->set('otpVia', 'whatsapp')
            ->assertViewHas('otpPicked', OtpChannel::SMS)
            ->set('name', 'فاطمة عبد الرحمن')
            ->set('phone', self::PHONE)
            ->call('sendCode')
            ->assertSee(__('patient.otp.sent_on.sms'));

        $this->assertCount(1, $this->sms->sent);
        $this->assertSame([], $this->whatsapp);
    }

    public function test_a_channel_down_by_the_alarm_is_not_offered(): void
    {
        config(['clinic.self_booking.otp.channels.active' => 'sms']);
        OtpAlarm::create(['channel' => OtpChannel::SMS, 'started_at' => Carbon::now()->subHour(), 'codes' => 5, 'phones' => 3, 'refused' => 0]);

        Livewire::test(BookVisit::class, ['slug' => $this->clinic->slug])
            ->call('start')
            ->assertViewHas('otpChoices', [OtpChannel::WHATSAPP])
            ->assertDontSeeHtml('data-otp-choices')
            ->set('otpVia', 'sms')
            ->set('name', 'فاطمة عبد الرحمن')
            ->set('phone', self::PHONE)
            ->call('sendCode')
            ->assertSee(__('patient.otp.sent_on.whatsapp'));

        $this->assertSame([], $this->sms->sent);
    }

    public function test_going_back_and_picking_the_other_channel_sends_a_new_code_there(): void
    {
        $page = $this->codeScreen();
        $this->assertCount(1, $this->whatsapp);

        Carbon::setTestNow(Carbon::now()->addSeconds(61));

        $page->call('back')
            ->set('otpVia', 'sms')
            ->call('sendCode')
            ->assertSet('step', 3)
            ->assertSee(__('patient.otp.sent_on.sms'));

        $this->assertCount(1, $this->sms->sent);

        // The same pick again reuses the code already on its way.
        $page->call('back')->call('sendCode')->assertSet('notice', __('patient.otp.still_valid'));
        $this->assertCount(1, $this->sms->sent);
    }

    public function test_a_plain_resend_stays_on_the_channel_the_patient_picked(): void
    {
        $page = Livewire::test(BookVisit::class, ['slug' => $this->clinic->slug])
            ->call('start')
            ->set('otpVia', 'sms')
            ->set('name', 'فاطمة عبد الرحمن')
            ->set('phone', self::PHONE)
            ->call('sendCode')
            ->assertSet('step', 3);

        Carbon::setTestNow(Carbon::now()->addSeconds(61));

        $page->call('resendCode')
            ->assertSet('failed', false)
            ->assertSee(__('patient.otp.sent_on.sms'));

        $this->assertCount(2, $this->sms->sent);
        $this->assertSame([], $this->whatsapp);
    }

    public function test_a_plain_resend_after_a_fallback_does_not_try_the_failed_channel_again(): void
    {
        $this->whatsappError = ['message' => 'Undeliverable', 'code' => 131026];
        $page = $this->codeScreen();
        $this->assertCount(1, $this->sms->sent);

        Carbon::setTestNow(Carbon::now()->addSeconds(61));
        $page->call('resendCode');

        $this->assertCount(2, $this->sms->sent);
        $this->assertSame(1, OtpSendAttempt::where('channel', 'whatsapp')->count());
    }

    public function test_a_plain_resend_leaves_a_channel_the_admin_turned_off(): void
    {
        $page = Livewire::test(BookVisit::class, ['slug' => $this->clinic->slug])
            ->call('start')
            ->set('otpVia', 'sms')
            ->set('name', 'فاطمة عبد الرحمن')
            ->set('phone', self::PHONE)
            ->call('sendCode');

        config(['clinic.self_booking.otp.channels.sms_enabled' => false]);
        Carbon::setTestNow(Carbon::now()->addSeconds(61));
        $page->call('resendCode')->assertSee(__('patient.otp.sent_on.whatsapp'));

        $this->assertCount(1, $this->sms->sent);
        $this->assertCount(1, $this->whatsapp);
    }

    public function test_a_code_is_good_for_ten_minutes_on_either_channel(): void
    {
        foreach (['whatsapp' => '01012225521', 'sms' => '01012225522'] as $channel => $phone) {
            config(['clinic.self_booking.otp.channels.active' => $channel]);
            $start = Carbon::parse(self::DAY.' 08:00:00', 'Africa/Cairo');
            Carbon::setTestNow($start);

            $verification = app(PhoneVerificationService::class)->request($this->clinic, $phone);
            $code = $channel === 'sms' ? $this->sms->lastCode() : end($this->whatsapp);

            $this->assertTrue($verification->expires_at->equalTo($start->copy()->addMinutes(10)), $channel);

            Carbon::setTestNow($start->copy()->addMinutes(10));
            $this->assertVerifyRefused($code, ApiErrorCode::OTP_EXPIRED, $phone);
        }
    }

    public function test_five_wrong_guesses_burn_a_whatsapp_code(): void
    {
        app(PhoneVerificationService::class)->request($this->clinic, self::PHONE);
        $code = end($this->whatsapp);
        $wrong = $code === '0000' ? '1111' : '0000';

        for ($i = 0; $i < 5; $i++) {
            $this->assertVerifyRefused($wrong, ApiErrorCode::OTP_INVALID);
        }

        $this->assertVerifyRefused($code, ApiErrorCode::OTP_TOO_MANY_ATTEMPTS);
    }

    private function codeScreen(string $phone = self::PHONE): Testable
    {
        return Livewire::test(BookVisit::class, ['slug' => $this->clinic->slug])
            ->call('start')
            ->set('name', 'فاطمة عبد الرحمن')
            ->set('phone', $phone)
            ->call('sendCode')
            ->assertSet('step', 3);
    }

    private function whatsAppAccepts(): void
    {
        Http::fake([self::ENDPOINT => function (Request $request) {
            if ($this->whatsappError !== null) {
                return Http::response(['error' => $this->whatsappError], 400);
            }

            $this->whatsapp[] = $request['template']['components'][0]['parameters'][0]['text'];

            return Http::response(['messages' => [['id' => 'wamid.'.count($this->whatsapp)]]]);
        }]);
    }

    private function assertVerifyRefused(string $code, ApiErrorCode $expected, string $phone = self::PHONE): void
    {
        try {
            app(PhoneVerificationService::class)->verify($this->clinic, $phone, $code);
            $this->fail('The code should have been refused.');
        } catch (ApiException $e) {
            $this->assertSame($expected, $e->errorCode);
        }
    }
}
