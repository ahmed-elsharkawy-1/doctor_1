<?php

namespace Tests\Feature\Patient;

use App\Enums\CancelReason;
use App\Enums\PatientClass;
use App\Models\Booking;
use App\Models\Patient;
use App\Services\V1\Patients\OnlineBookingService;
use App\Services\V1\Queue\BookingStatusService;
use App\Services\V1\Reliability\PatientClassifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\InteractsWithClinic;
use Tests\TestCase;

/**
 * The four classes (docs/PLAN-booking-reliability.md, Step 2.1), read from
 * the last 10 counted bookings.
 */
class PatientClassTest extends TestCase
{
    use InteractsWithClinic, RefreshDatabase;

    private Patient $patient;

    private int $day = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-30 12:00:00', 'Africa/Cairo'));

        $this->setUpClinic();
        $this->clinic->update(['no_show_block_enabled' => true]);

        $this->patient = Patient::factory()->create(['clinic_id' => $this->clinic->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** The next day of October at 20:00, booked days before. */
    private function next(): Carbon
    {
        return Carbon::parse('2026-10-01 20:00', 'Africa/Cairo')->addDays($this->day++);
    }

    private function attended(int $times = 1, int $lateBy = 0): void
    {
        for ($i = 0; $i < $times; $i++) {
            $start = $this->next();
            Booking::factory()->forClinic($this->clinic)->at($start)->done()->create([
                'patient_id' => $this->patient->id,
                'arrived_at' => $start->copy()->addMinutes($lateBy),
                'created_at' => $start->copy()->subDays(3),
            ]);
        }
    }

    private function noShow(int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            $start = $this->next();
            Booking::factory()->forClinic($this->clinic)->at($start)->noShow()->create([
                'patient_id' => $this->patient->id,
                'cancelled_at' => $start->copy()->setTime(23, 0),
                'created_at' => $start->copy()->subDays(3),
            ]);
        }
    }

    private function cancelled(int $hoursBefore, int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            $start = $this->next();
            Booking::factory()->forClinic($this->clinic)->at($start)->cancelled(CancelReason::PATIENT_CANCELLED)->create([
                'patient_id' => $this->patient->id,
                'cancelled_at' => $start->copy()->subHours($hoursBefore),
                'created_at' => $start->copy()->subDays(3),
            ]);
        }
    }

    private function classOf(): PatientClass
    {
        return app(PatientClassifier::class)->for($this->patient->fresh())->class;
    }

    public function test_nothing_on_record_is_new(): void
    {
        $this->assertSame(PatientClass::NEW, $this->classOf());
    }

    public function test_early_cancels_alone_leave_her_new(): void
    {
        $this->cancelled(hoursBefore: 30, times: 2);

        $this->assertSame(PatientClass::NEW, $this->classOf());
    }

    public function test_three_attended_and_nothing_missed_is_very_committed(): void
    {
        $this->attended(3);

        $this->assertSame(PatientClass::VERY_COMMITTED, $this->classOf());
    }

    /** 100%, but only two visits: not yet enough to skip her confirmation call. */
    public function test_two_perfect_visits_are_committed(): void
    {
        $this->attended(2);

        $this->assertSame(PatientClass::COMMITTED, $this->classOf());
    }

    /** 3 of 4 = 75%. */
    public function test_seventy_percent_or_more_is_committed(): void
    {
        $this->attended(3);
        $this->noShow();

        $this->assertSame(PatientClass::COMMITTED, $this->classOf());
    }

    /** 2 of 3 = 66%. */
    public function test_under_seventy_percent_is_not_committed(): void
    {
        $this->attended(2);
        $this->cancelled(hoursBefore: 2);

        $record = app(PatientClassifier::class)->for($this->patient->fresh());
        $this->assertSame(PatientClass::NOT_COMMITTED, $record->class);
        $this->assertSame(66, $record->rate);
        $this->assertSame(1, $record->lateCancels);
    }

    /** Only the last 10 count: an old bad stretch is forgiven. */
    public function test_only_the_last_ten_count(): void
    {
        $this->noShow(3);
        $this->attended(10);

        $this->assertSame(PatientClass::VERY_COMMITTED, $this->classOf());
    }

    public function test_the_summary_reads_her_record(): void
    {
        $this->attended(1);
        $this->noShow(1);
        $this->cancelled(hoursBefore: 30);

        $summary = app(PatientClassifier::class)->for($this->patient->fresh())->summary();

        $this->assertSame(implode(' · ', [
            __('reliability.summary.attended', ['count' => 1, 'of' => 2]),
            __('reliability.summary.no_shows', ['count' => 1]),
            __('reliability.summary.early_cancels', ['count' => 1]),
        ]), $summary);
    }

    public function test_she_comes_late_from_forty_minutes_on_average(): void
    {
        $this->attended(2, lateBy: 45);

        $record = app(PatientClassifier::class)->for($this->patient->fresh());
        $this->assertSame(45, $record->averageDelay);
        $this->assertTrue($record->comesLate());
    }

    public function test_many_patients_are_read_in_one_go(): void
    {
        $this->attended(3);
        $other = Patient::factory()->create(['clinic_id' => $this->clinic->id]);

        $records = app(PatientClassifier::class)->forPatients($this->clinic, [$this->patient->id, $other->id]);

        $this->assertSame(PatientClass::VERY_COMMITTED, $records[$this->patient->id]->class);
        $this->assertSame(PatientClass::NEW, $records[$other->id]->class);
    }

    /** Planning ahead, however often, does not pause a very committed patient. */
    public function test_a_very_committed_patient_is_not_paused_for_early_cancels(): void
    {
        $this->attended(3);

        foreach (['2026-11-22', '2026-11-25', '2026-11-29'] as $cancelDay) {
            $start = Carbon::parse($cancelDay.' 20:00', 'Africa/Cairo')->addDays(2);
            $booking = Booking::factory()->forClinic($this->clinic)->at($start)->create([
                'patient_id' => $this->patient->id,
                'created_at' => $start->copy()->subDays(5),
            ]);
            Carbon::setTestNow(Carbon::parse($cancelDay.' 10:00', 'Africa/Cairo'));
            app(BookingStatusService::class)->cancel($booking, CancelReason::PATIENT_CANCELLED);
        }

        Carbon::setTestNow(Carbon::parse('2026-11-29 12:00:00', 'Africa/Cairo'));

        $this->assertNull(app(OnlineBookingService::class)->pausedUntil($this->patient->fresh()));
    }
}
