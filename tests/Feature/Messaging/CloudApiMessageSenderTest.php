<?php

namespace Tests\Feature\Messaging;

use App\Enums\DayOfWeek;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Booking;
use App\Models\MessageTemplate;
use App\Models\OutboundMessage;
use App\Models\Patient;
use App\Services\Messaging\CloudApiMessageSender;
use App\Services\V1\Messaging\WhatsAppMessagingService;
use Database\Seeders\MessageTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Concerns\InteractsWithClinic;
use Tests\TestCase;

/**
 * What actually reaches Meta.
 *
 * The templates are approved and immutable: a body parameter count that does
 * not match is rejected whole, and so is a language code that names a
 * translation the template does not have. Both are pinned here against the
 * definitions read back from the Graph API, because neither is visible from
 * anywhere else in the codebase.
 */
class CloudApiMessageSenderTest extends TestCase
{
    use InteractsWithClinic, RefreshDatabase;

    private const ENDPOINT = 'https://graph.facebook.com/v25.0/PHONE_ID/messages';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-09-03 08:00:00', 'Africa/Cairo'));

        $this->setUpClinic();
        $this->seed(MessageTemplateSeeder::class);

        $schedule = $this->clinic->scheduleFor(DayOfWeek::THURSDAY);
        $schedule->update(['is_open' => true]);
        $schedule->periods()->create(['start_time' => '09:00', 'end_time' => '13:00']);

        $this->clinic->update([
            'address' => '12 شارع مصدق، الدقي',
            'phone' => '+201012223344',
            'patient_arrival_lead_minutes' => 15,
        ]);

        // Nothing must reach a driver except through the explicit call each
        // test makes.
        Queue::fake();

        config([
            'services.whatsapp.token' => 'test-token',
            'services.whatsapp.phone_number_id' => 'PHONE_ID',
            'services.whatsapp.api_version' => 'v25.0',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private int $patientSeq = 0;

    private function booking(): Booking
    {
        // A clinic cannot hold two patients on one number, and some tests queue
        // several messages in a row.
        $phone = '+2010123456'.str_pad((string) (++$this->patientSeq), 2, '0', STR_PAD_LEFT);

        $patient = Patient::factory()->for($this->clinic)->create([
            'name' => 'سارة أحمد',
            'phone' => $phone,
            'whatsapp_opt_in_at' => now(),
        ]);

        return Booking::factory()->forClinic($this->clinic)
            ->at(Carbon::parse('2026-09-03 18:30', $this->clinic->timezone))
            ->create(['patient_id' => $patient->id]);
    }

    /**
     * Queues one message the way the app does, then hands it back unsent —
     * the queue is faked, so nothing has gone through a driver yet.
     */
    private function queueMessage(string $templateKey): OutboundMessage
    {
        $booking = $this->booking();
        $messaging = app(WhatsAppMessagingService::class);

        match ($templateKey) {
            WhatsAppMessagingService::CONFIRMATION_KEY => $messaging->sendConfirmation($this->clinic, $booking),
            WhatsAppMessagingService::VISIT_COMPLETED_KEY => $messaging->sendVisitCompleted($this->clinic, $booking),
            WhatsAppMessagingService::REMINDER_KEY => $messaging->sendReminder($this->clinic, $booking),
            WhatsAppMessagingService::DAILY_REMINDER_KEY => $messaging->sendDailyReminder($this->clinic, $booking),
            default => $messaging->sendForBooking($this->clinic, $booking->id, $templateKey),
        };

        // By key, not just the newest row: the confirmation is followed by
        // the visit guidelines.
        return OutboundMessage::where('template_key', $templateKey)->latest('id')->firstOrFail();
    }

    /*
    |--------------------------------------------------------------------------
    | The confirmation — 6 body params and a URL button
    |--------------------------------------------------------------------------
    */

    public function test_the_confirmation_is_posted_in_the_approved_shape(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['messages' => [['id' => 'wamid.TEST']]])]);

        $message = $this->queueMessage(WhatsAppMessagingService::CONFIRMATION_KEY);

        app(CloudApiMessageSender::class)->send($message);

        Http::assertSent(function ($request) {
            $body = $request->data();

            $this->assertSame('whatsapp', $body['messaging_product']);
            // International, digits only — no leading plus.
            $this->assertSame('201012345601', $body['to']);
            $this->assertSame('template', $body['type']);
            $this->assertSame('appointment_booking_confirmation_v5', $body['template']['name']);
            $this->assertSame('ar', $body['template']['language']['code']);

            [$bodyComponent, $buttonComponent] = $body['template']['components'];

            $this->assertSame('body', $bodyComponent['type']);
            // No arrival lead: it moved to the visit guidelines. {{5}} is the
            // branch, {{6}} its address.
            $this->assertCount(6, $bodyComponent['parameters']);
            $this->assertSame('سارة أحمد', $bodyComponent['parameters'][0]['text']);
            $this->assertSame('12 شارع مصدق، الدقي', $bodyComponent['parameters'][5]['text']);

            $this->assertSame('button', $buttonComponent['type']);
            $this->assertSame('url', $buttonComponent['sub_type']);
            $this->assertSame('0', $buttonComponent['index']);
            $this->assertStringStartsWith('booking/', $buttonComponent['parameters'][0]['text']);

            return true;
        });

        $message->refresh();

        $this->assertSame('sent', $message->status);
        $this->assertSame('wamid.TEST', $message->provider_message_id);
        $this->assertNotNull($message->sent_at);
        $this->assertNull($message->error);
    }

    /*
    |--------------------------------------------------------------------------
    | The visit guidelines — 2 body params, a quick reply and no URL button
    |--------------------------------------------------------------------------
    */

    public function test_the_visit_guidelines_follow_the_confirmation_in_the_approved_shape(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['messages' => [['id' => 'wamid.GUIDE']]])]);

        $this->queueMessage(WhatsAppMessagingService::CONFIRMATION_KEY);
        $booking = Booking::latest('id')->firstOrFail();

        $this->assertSame(
            [WhatsAppMessagingService::CONFIRMATION_KEY, WhatsAppMessagingService::VISIT_GUIDELINES_KEY],
            OutboundMessage::where('booking_id', $booking->id)->orderBy('id')->pluck('template_key')->all(),
        );

        $guidelines = OutboundMessage::where('template_key', WhatsAppMessagingService::VISIT_GUIDELINES_KEY)->sole();

        app(CloudApiMessageSender::class)->send($guidelines);

        Http::assertSent(function ($request) use ($booking) {
            $template = $request->data()['template'];

            $this->assertSame('visit_guidelines', $template['name']);
            $this->assertSame('ar', $template['language']['code']);

            // The Cancel quick reply takes no parameter, so the body is all.
            $this->assertCount(1, $template['components']);
            $this->assertSame('body', $template['components'][0]['type']);

            $parameters = array_column($template['components'][0]['parameters'], 'text');

            // A bare number: the template prints "دقيقة" itself.
            $this->assertSame(['15', $booking->trackingUrl()], $parameters);

            return true;
        });

        $this->assertStringContainsString('احضر قبل موعدك بـ 15 دقيقة.', $guidelines->rendered_body);
    }

    public function test_the_visit_guidelines_wait_a_moment_behind_the_confirmation(): void
    {
        $this->queueMessage(WhatsAppMessagingService::CONFIRMATION_KEY);

        $guidelines = OutboundMessage::where('template_key', WhatsAppMessagingService::VISIT_GUIDELINES_KEY)->sole();

        Queue::assertPushed(
            SendWhatsAppMessage::class,
            fn (SendWhatsAppMessage $job): bool => $job->messageId === $guidelines->id && $job->delay !== null,
        );
    }

    public function test_an_emergency_booking_gets_no_visit_guidelines(): void
    {
        $booking = $this->booking();
        $booking->update(['start_at' => null, 'end_at' => null]);

        app(WhatsAppMessagingService::class)->sendConfirmation($this->clinic, $booking->fresh());

        $this->assertSame(
            [WhatsAppMessagingService::CONFIRMATION_KEY],
            OutboundMessage::pluck('template_key')->all(),
        );
    }

    /*
    |--------------------------------------------------------------------------
    | The rating — 1 body param and two URL buttons
    |--------------------------------------------------------------------------
    */

    public function test_the_rating_is_posted_with_the_patient_name_and_two_buttons(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['messages' => [['id' => 'wamid.RATE']]])]);

        $message = $this->queueMessage(WhatsAppMessagingService::VISIT_COMPLETED_KEY);

        app(CloudApiMessageSender::class)->send($message);

        Http::assertSent(function ($request) {
            $template = $request->data()['template'];

            $this->assertSame('appointment_rating_v4', $template['name']);
            $this->assertSame('ar', $template['language']['code']);

            [$bodyComponent, $rate, $book] = $template['components'];

            $this->assertSame('body', $bodyComponent['type']);
            $this->assertSame([['type' => 'text', 'text' => 'سارة أحمد']], $bodyComponent['parameters']);

            // Rate first, then book — each on its own button index.
            $this->assertSame(['button', 'url', '0'], [$rate['type'], $rate['sub_type'], $rate['index']]);
            $this->assertStringStartsWith('review/', $rate['parameters'][0]['text']);

            $this->assertSame(['button', 'url', '1'], [$book['type'], $book['sub_type'], $book['index']]);
            $this->assertSame($this->clinic->slug.'/book', $book['parameters'][0]['text']);

            return true;
        });

        // The first button stays where it always was, for the messages page.
        $this->assertStringStartsWith('review/', $message->button_suffix);
        $this->assertStringContainsString('أهلاً سارة أحمد،', $message->rendered_body);
    }

    /*
    |--------------------------------------------------------------------------
    | The reminders — the turn alert has the link button, the confirm-or-
    | cancel one has Confirm/Cancel instead
    |--------------------------------------------------------------------------
    */

    public function test_the_turn_alert_carries_only_the_name_and_the_link(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['messages' => [['id' => 'wamid.REMIND']]])]);

        app(CloudApiMessageSender::class)->send($this->queueMessage(WhatsAppMessagingService::REMINDER_KEY));

        Http::assertSent(function ($request) {
            $template = $request->data()['template'];

            $this->assertSame('appointment_reminder_v3', $template['name']);
            $this->assertSame('ar', $template['language']['code']);

            [$bodyComponent, $buttonComponent] = $template['components'];

            $this->assertSame('body', $bodyComponent['type']);
            $this->assertCount(2, $bodyComponent['parameters']);
            $this->assertSame('سارة أحمد', $bodyComponent['parameters'][0]['text']);

            $this->assertSame('button', $buttonComponent['type']);
            $this->assertSame('url', $buttonComponent['sub_type']);
            $this->assertStringStartsWith('booking/', $buttonComponent['parameters'][0]['text']);

            return true;
        });
    }

    public function test_the_daily_reminder_is_posted_in_the_approved_shape(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['messages' => [['id' => 'wamid.REMIND']]])]);

        app(CloudApiMessageSender::class)->send($this->queueMessage(WhatsAppMessagingService::DAILY_REMINDER_KEY));

        Http::assertSent(function ($request) {
            $template = $request->data()['template'];

            $this->assertSame('appointment_reminder_today_v3', $template['name']);
            $this->assertSame('ar', $template['language']['code']);

            // No link and no URL button: the only actions are Confirm/Cancel.
            $this->assertCount(1, $template['components']);
            $this->assertSame('body', $template['components'][0]['type']);

            $parameters = $template['components'][0]['parameters'];

            // Patient, date, time, doctor, branch — no address.
            $this->assertCount(5, $parameters);
            $this->assertSame('سارة أحمد', $parameters[0]['text']);
            $this->assertSame('3 سبتمبر 2026', $parameters[1]['text']);
            $this->assertSame('6:30 مساءً', $parameters[2]['text']);

            return true;
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Free text inside the 24-hour session
    |--------------------------------------------------------------------------
    */

    public function test_a_free_text_follow_up_is_posted_as_text_not_a_template(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['messages' => [['id' => 'wamid.TEXT']]])]);

        $id = (new CloudApiMessageSender)->sendText('+20 101 234 5678', 'تم تأكيد حضورك');

        $this->assertSame('wamid.TEXT', $id);

        Http::assertSent(fn ($request): bool => $request['to'] === '201012345678'
            && $request['type'] === 'text'
            && $request['text']['body'] === 'تم تأكيد حضورك'
            && ! isset($request['template']));
    }

    /*
    |--------------------------------------------------------------------------
    | The cancellation — 5 body params and a button to rebook
    |--------------------------------------------------------------------------
    */

    public function test_the_cancellation_is_posted_with_five_params_and_a_rebooking_button(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['messages' => [['id' => 'wamid.CANCEL']]])]);

        $message = $this->queueMessage('day_cancelled');

        app(CloudApiMessageSender::class)->send($message);

        Http::assertSent(function ($request) {
            $template = $request->data()['template'];

            $this->assertSame('booking_cancellation_v3', $template['name']);
            $this->assertSame('ar', $template['language']['code']);

            [$bodyComponent, $buttonComponent] = $template['components'];

            // Patient, the cancelled date and time, the branch, its phone.
            $values = array_column($bodyComponent['parameters'], 'text');
            $this->assertCount(5, $values);
            $this->assertSame(['سارة أحمد', '3 سبتمبر 2026', '6:30 مساءً'], array_slice($values, 0, 3));
            $this->assertSame('+201012223344', $values[4]);

            $this->assertSame('button', $buttonComponent['type']);
            $this->assertSame('url', $buttonComponent['sub_type']);
            $this->assertSame('0', $buttonComponent['index']);
            $this->assertSame($this->clinic->slug.'/book', $buttonComponent['parameters'][0]['text']);

            return true;
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Failure
    |--------------------------------------------------------------------------
    */

    public function test_metas_own_error_is_recorded_rather_than_a_status_code(): void
    {
        Http::fake([self::ENDPOINT => Http::response([
            'error' => ['message' => 'Template name does not exist in the translation'],
        ], 400)]);

        $message = $this->queueMessage(WhatsAppMessagingService::CONFIRMATION_KEY);

        try {
            app(CloudApiMessageSender::class)->send($message);
            $this->fail('A failed send must throw so the job can retry.');
        } catch (RuntimeException $e) {
            $this->assertSame('Template name does not exist in the translation', $e->getMessage());
        }

        // The job's handler is what records the failure, so the row is
        // untouched here — it must not have been marked sent.
        $this->assertNotSame('sent', $message->fresh()->status);
    }

    /*
    |--------------------------------------------------------------------------
    | How the values read on a phone
    |--------------------------------------------------------------------------
    */

    /**
     * The confirmation prints the name under its own label and expects the
     * honorific with it — whichever way the clinic typed it.
     */
    public function test_the_confirmation_always_carries_one_honorific(): void
    {
        foreach (['د. سارة النجار', 'سارة النجار', 'الدكتورة سارة النجار'] as $stored) {
            $this->clinic->doctor->update(['name' => $stored]);

            $this->assertSame(
                'د. سارة النجار',
                $this->queueMessage(WhatsAppMessagingService::CONFIRMATION_KEY)->variables[3],
                "Stored as [{$stored}]",
            );
        }
    }

    /**
     * Dates, times and minutes are generated in Western digits. An address is
     * typed by hand and may not be, and one message carrying both looks broken.
     */
    public function test_arabic_indic_digits_in_stored_text_are_brought_into_line(): void
    {
        $this->clinic->update(['address' => '١٢ شارع مصدق، الدقي، الجيزة']);

        $variables = $this->queueMessage(WhatsAppMessagingService::CONFIRMATION_KEY)->variables;

        $this->assertSame('12 شارع مصدق، الدقي، الجيزة', $variables[5]);

        foreach ($variables as $value) {
            $this->assertDoesNotMatchRegularExpression('/[٠-٩۰-۹]/u', (string) $value);
        }
    }

    public function test_it_refuses_to_send_without_credentials(): void
    {
        Http::fake();

        config(['services.whatsapp.token' => '', 'services.whatsapp.phone_number_id' => '']);

        $message = $this->queueMessage(WhatsAppMessagingService::CONFIRMATION_KEY);

        $this->expectException(RuntimeException::class);

        app(CloudApiMessageSender::class)->send($message);
    }

    public function test_an_unmapped_template_is_refused_before_anything_is_queued(): void
    {
        MessageTemplate::create([
            'key' => 'something_new',
            'category' => 'utility',
            'is_broadcast' => true,
            'provider_template_name' => 'something_new',
            'language_code' => 'ar',
            'body_ar' => 'مرحباً {{1}}',
            'is_active' => true,
        ]);

        $this->expectException(RuntimeException::class);

        // Better to fail loudly here than to post a body Meta will reject.
        $this->queueMessage('something_new');
    }

    /*
    |--------------------------------------------------------------------------
    | Sending to a clinic account rather than a patient
    |--------------------------------------------------------------------------
    */

    /** The doctor's report goes to a number, not to a patient record. */
    public function test_a_template_can_be_sent_straight_to_a_number(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['messages' => [['id' => 'wamid.REPORT']]])]);
        $template = MessageTemplate::where('key', 'clinic_report')->firstOrFail();

        $id = (new CloudApiMessageSender)->sendTemplate(
            '+20 100 123 4567',
            $template,
            ['أمس', 'عيادة تجريبية', '4', '940 ج.م'],
            'day/2026-10-03',
        );

        $this->assertSame('wamid.REPORT', $id);

        Http::assertSent(function ($request): bool {
            $components = collect($request['template']['components'])->keyBy('type');

            return $request['to'] === '201001234567'
                && $request['template']['name'] === 'clinic_report'
                && array_column($components['body']['parameters'], 'text') === ['أمس', 'عيادة تجريبية', '4', '940 ج.م']
                && $components['button']['parameters'][0]['text'] === 'day/2026-10-03';
        });
    }

    public function test_a_refused_template_send_says_why(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['error' => ['message' => 'Template not approved']], 400)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Template not approved');

        (new CloudApiMessageSender)->sendTemplate(
            '+201001234567',
            MessageTemplate::where('key', 'clinic_report')->firstOrFail(),
            ['a', 'b', 'c', 'd'],
            null,
        );
    }
}
