<?php

namespace Tests\Feature\Console;

use App\Enums\BookingStatus;
use App\Enums\CancelReason;
use App\Enums\ClosedBy;
use App\Enums\PatientResponse;
use App\Enums\PatientResponseSource;
use App\Models\Booking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\InteractsWithClinic;
use Tests\TestCase;

/**
 * Fills in who closed the bookings that ended before it was recorded. Exact
 * where the old columns say it outright; inferred — and marked so — where
 * only the end-of-day job's timing gives it away.
 */
class BackfillClosedByTest extends TestCase
{
    use InteractsWithClinic, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClinic();
    }

    private function closed(array $attributes): Booking
    {
        return Booking::factory()
            ->forClinic($this->clinic)
            ->at(Carbon::parse('2026-08-07 19:00', 'Africa/Cairo'), 20)
            ->create($attributes);
    }

    private function assertBackfilled(Booking $booking, ClosedBy $by, bool $inferred): void
    {
        $booking->refresh();

        $this->assertSame($by, $booking->closed_by, 'closed_by of booking '.$booking->id);
        $this->assertSame($inferred, $booking->closed_by_inferred, 'inferred of booking '.$booking->id);
    }

    public function test_cancellations_are_known_exactly(): void
    {
        $whatsapp = $this->closed([
            'status' => BookingStatus::CANCELLED,
            'cancel_reason' => CancelReason::PATIENT_CANCELLED,
            'cancelled_at' => '2026-08-07 11:12:13',
            'patient_response' => PatientResponse::CANCELLED,
            'patient_response_source' => PatientResponseSource::WHATSAPP,
        ]);
        $secretary = $this->closed([
            'status' => BookingStatus::CANCELLED,
            'cancel_reason' => CancelReason::PATIENT_CANCELLED,
            'cancelled_at' => '2026-08-07 12:00:05',
        ]);
        $emergency = $this->closed(['status' => BookingStatus::CANCELLED, 'cancel_reason' => CancelReason::EMERGENCY]);
        $incomplete = $this->closed(['status' => BookingStatus::CANCELLED, 'cancel_reason' => CancelReason::INCOMPLETE]);
        $noReason = $this->closed(['status' => BookingStatus::CANCELLED, 'cancel_reason' => null]);

        $this->artisan('bookings:backfill-closed-by')->assertSuccessful();

        $this->assertBackfilled($whatsapp, ClosedBy::WHATSAPP, false);
        $this->assertBackfilled($secretary, ClosedBy::CLINIC, false);
        $this->assertBackfilled($emergency, ClosedBy::CLINIC, false);
        $this->assertBackfilled($incomplete, ClosedBy::DAILY_JOB, false);
        $this->assertBackfilled($noReason, ClosedBy::CLINIC, true);
    }

    /**
     * The end-of-day job runs on the hour, so its no-shows carry a time in
     * the first seconds of an hour; a secretary's tap almost never does.
     */
    public function test_no_shows_are_inferred_from_the_jobs_timing(): void
    {
        $byJob = $this->closed(['status' => BookingStatus::NO_SHOW, 'cancelled_at' => '2026-08-08 06:00:04']);
        $bySecretary = $this->closed(['status' => BookingStatus::NO_SHOW, 'cancelled_at' => '2026-08-07 21:37:52']);
        $lateInTheMinute = $this->closed(['status' => BookingStatus::NO_SHOW, 'cancelled_at' => '2026-08-07 22:00:45']);

        $this->artisan('bookings:backfill-closed-by')->assertSuccessful();

        $this->assertBackfilled($byJob, ClosedBy::DAILY_JOB, true);
        $this->assertBackfilled($bySecretary, ClosedBy::CLINIC, true);
        $this->assertBackfilled($lateInTheMinute, ClosedBy::CLINIC, true);
    }

    /**
     * The job finishes a visit at call-in plus its length, written on the
     * hour. A secretary's past-day correction uses the same finish time but
     * not the job's hour; a live tap uses neither.
     */
    public function test_finished_visits(): void
    {
        $live = $this->closed([
            'status' => BookingStatus::DONE,
            'called_in_at' => '2026-08-07 19:05:00',
            'completed_at' => '2026-08-07 19:21:37',
        ]);
        $byJob = $this->closed([
            'status' => BookingStatus::DONE,
            'called_in_at' => '2026-08-07 19:05:00',
            'completed_at' => '2026-08-07 19:25:00',
        ]);
        $byJob->forceFill(['updated_at' => '2026-08-08 06:00:02'])->saveQuietly();
        $correction = $this->closed([
            'status' => BookingStatus::DONE,
            'called_in_at' => '2026-08-07 19:05:00',
            'completed_at' => '2026-08-07 19:25:00',
        ]);
        $correction->forceFill(['updated_at' => '2026-08-08 10:14:41'])->saveQuietly();

        $this->artisan('bookings:backfill-closed-by')->assertSuccessful();

        $this->assertBackfilled($live, ClosedBy::CLINIC, false);
        $this->assertBackfilled($byJob, ClosedBy::DAILY_JOB, true);
        $this->assertBackfilled($correction, ClosedBy::CLINIC, true);
    }

    public function test_open_and_already_recorded_bookings_are_left_alone(): void
    {
        $open = $this->closed(['status' => BookingStatus::BOOKED]);
        $recorded = $this->closed([
            'status' => BookingStatus::NO_SHOW,
            'cancelled_at' => '2026-08-08 06:00:04',
            'closed_by' => ClosedBy::CLINIC,
        ]);

        $this->artisan('bookings:backfill-closed-by')->assertSuccessful();

        $this->assertNull($open->fresh()->closed_by);
        $this->assertBackfilled($recorded, ClosedBy::CLINIC, false);
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        $booking = $this->closed(['status' => BookingStatus::CANCELLED, 'cancel_reason' => CancelReason::EMERGENCY]);

        $this->artisan('bookings:backfill-closed-by', ['--dry-run' => true])
            ->expectsOutputToContain('clinic')
            ->assertSuccessful();

        $this->assertNull($booking->fresh()->closed_by);
    }
}
