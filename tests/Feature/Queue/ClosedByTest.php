<?php

namespace Tests\Feature\Queue;

use App\Enums\BookingStatus;
use App\Enums\CancelReason;
use App\Enums\ClosedBy;
use App\Models\Booking;
use App\Services\Messaging\MessageSender;
use App\Services\V1\Messaging\WhatsAppMessagingService;
use Database\Seeders\MessageTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithClinic;
use Tests\Support\RecordingMessageSender;
use Tests\TestCase;

/**
 * Who closed a booking — the secretary, the patient from WhatsApp, or the
 * end-of-day job — recorded by each path that ends one, so the product team
 * can tell them apart. (The WhatsApp tap and the postponement are asserted in
 * ReminderReplyTest and PostponeTest.)
 */
class ClosedByTest extends TestCase
{
    use InteractsWithClinic, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-08-08 10:00:00', 'Africa/Cairo'));

        $this->setUpClinic();
        $this->app->instance(MessageSender::class, new RecordingMessageSender);
        Sanctum::actingAs($this->secretary);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function booking(string $day = '2026-08-08', array $attributes = []): Booking
    {
        return Booking::factory()
            ->forClinic($this->clinic)
            ->at(Carbon::parse($day.' 09:00', 'Africa/Cairo'))
            ->create($attributes);
    }

    private function assertClosedBy(ClosedBy $expected, Booking $booking): void
    {
        $booking->refresh();

        $this->assertSame($expected, $booking->closed_by);
        $this->assertFalse($booking->closed_by_inferred);
    }

    public function test_a_booking_still_open_has_nobody_closing_it(): void
    {
        $this->assertNull($this->booking()->fresh()->closed_by);
    }

    public function test_the_secretary_cancelling_for_the_patient(): void
    {
        $booking = $this->booking();

        $this->postJson(route('api.v1.bookings.cancel', $booking), ['reason' => CancelReason::PATIENT_CANCELLED->value])
            ->assertOk();

        $this->assertClosedBy(ClosedBy::CLINIC, $booking);
    }

    public function test_the_secretary_marking_a_no_show(): void
    {
        $booking = $this->booking();

        $this->postJson(route('api.v1.bookings.status', $booking), ['to' => 'no_show'])->assertOk();

        $this->assertClosedBy(ClosedBy::CLINIC, $booking);
    }

    public function test_the_secretary_finishing_a_visit(): void
    {
        $booking = $this->booking(attributes: ['status' => BookingStatus::WITH_DOCTOR, 'called_in_at' => now()]);

        $this->postJson(route('api.v1.bookings.status', $booking), ['to' => 'done'])->assertOk();

        $this->assertClosedBy(ClosedBy::CLINIC, $booking);
    }

    /** A night put right the morning after is still the secretary's doing. */
    public function test_a_past_day_correction_is_the_secretarys(): void
    {
        $booking = $this->booking('2026-08-07');

        $this->postJson(route('api.v1.bookings.status', $booking), ['to' => 'no_show'])->assertOk();

        $this->assertClosedBy(ClosedBy::CLINIC, $booking);
    }

    public function test_cancelling_the_day_from_the_messages_screen(): void
    {
        $this->seed(MessageTemplateSeeder::class);
        $booking = $this->booking();

        app(WhatsAppMessagingService::class)->broadcast(
            $this->clinic,
            WhatsAppMessagingService::CANCELS_THE_DAY_KEY,
            bookingIds: [$booking->id],
        );

        $this->assertSame(BookingStatus::CANCELLED, $booking->fresh()->status);
        $this->assertClosedBy(ClosedBy::CLINIC, $booking);
    }

    /** The three things the end-of-day close does, each its own. */
    public function test_the_end_of_day_job(): void
    {
        $neverCame = $this->booking('2026-08-07');
        $neverWentIn = $this->booking('2026-08-07', ['status' => BookingStatus::ARRIVED, 'arrived_at' => '2026-08-07 08:50:00']);
        $neverMarkedDone = $this->booking('2026-08-07', ['status' => BookingStatus::WITH_DOCTOR, 'called_in_at' => '2026-08-07 09:00:00']);

        $this->artisan('clinic:close-day')->assertSuccessful();

        $this->assertSame(BookingStatus::NO_SHOW, $neverCame->fresh()->status);
        $this->assertClosedBy(ClosedBy::DAILY_JOB, $neverCame);

        $this->assertSame(CancelReason::INCOMPLETE, $neverWentIn->fresh()->cancel_reason);
        $this->assertClosedBy(ClosedBy::DAILY_JOB, $neverWentIn);

        $this->assertSame(BookingStatus::DONE, $neverMarkedDone->fresh()->status);
        $this->assertClosedBy(ClosedBy::DAILY_JOB, $neverMarkedDone);
    }

    /** What the job leaves alone keeps whoever closed it. */
    public function test_the_job_does_not_overwrite_a_booking_already_closed(): void
    {
        $byHand = $this->booking('2026-08-07', [
            'status' => BookingStatus::DONE,
            'closed_by' => ClosedBy::CLINIC,
        ]);

        $this->artisan('clinic:close-day')->assertSuccessful();

        $this->assertClosedBy(ClosedBy::CLINIC, $byHand);
    }
}
