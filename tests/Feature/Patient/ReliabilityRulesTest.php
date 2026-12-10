<?php

namespace Tests\Feature\Patient;

use App\Enums\BookingOutcome;
use App\Enums\BookingSource;
use App\Enums\BookingStatus;
use App\Enums\CancelReason;
use App\Enums\OnlineBookingBlockReason;
use App\Models\Booking;
use App\Models\Patient;
use App\Services\V1\Patients\OnlineBookingService;
use App\Services\V1\Queue\BookingStatusService;
use App\Services\V1\Reliability\BookingOutcomes;
use App\Services\V1\Reliability\Outcome;
use App\Services\V1\Reliability\PatientLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\InteractsWithClinic;
use Tests\TestCase;

/**
 * The booking reliability rules (docs/PLAN-booking-reliability.md, Phase 1):
 * early and late cancels, the pauses after them, the points ban and how it
 * lifts on its own.
 */
class ReliabilityRulesTest extends TestCase
{
    use InteractsWithClinic, RefreshDatabase;

    private Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-10 12:00:00', 'Africa/Cairo'));

        $this->setUpClinic();
        $this->clinic->update(['no_show_block_enabled' => true]);

        $this->patient = Patient::factory()->create([
            'clinic_id' => $this->clinic->id,
            'phone' => '+201012225521',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** A booking made well before anything else in the test, so it is never read as a rebooking. */
    private function booking(string $startAt, array $attributes = []): Booking
    {
        $start = Carbon::parse($startAt, 'Africa/Cairo');

        return Booking::factory()->forClinic($this->clinic)->at($start)->create($attributes + [
            'patient_id' => $this->patient->id,
            'created_at' => $start->copy()->subDays(4),
        ]);
    }

    /** She cancels at `$at` (clinic time), the way the secretary records it. */
    private function cancel(string $startAt, string $at, CancelReason $reason = CancelReason::PATIENT_CANCELLED): Booking
    {
        $booking = $this->booking($startAt);

        return $this->at($at, fn () => app(BookingStatusService::class)->cancel($booking, $reason));
    }

    private function noShow(string $startAt): Booking
    {
        $booking = $this->booking($startAt);
        $evening = Carbon::parse($startAt, 'Africa/Cairo')->setTime(23, 0)->format('Y-m-d H:i');

        return $this->at($evening, fn () => app(BookingStatusService::class)->update($booking, BookingStatus::NO_SHOW));
    }

    private function attended(string $startAt, BookingSource $source = BookingSource::CLINIC): Booking
    {
        $booking = $this->booking($startAt, ['source' => $source]);
        $evening = Carbon::parse($startAt, 'Africa/Cairo')->addMinutes(30)->format('Y-m-d H:i');

        return $this->at($evening, function () use ($booking) {
            $status = app(BookingStatusService::class);
            $status->arrive($booking);
            $status->callIn($booking->refresh());

            return $status->complete($booking->refresh());
        });
    }

    private function at(string $moment, callable $do): mixed
    {
        $now = Carbon::now();
        Carbon::setTestNow(Carbon::parse($moment, 'Africa/Cairo'));

        try {
            return $do();
        } finally {
            Carbon::setTestNow($now);
        }
    }

    private function service(): OnlineBookingService
    {
        return app(OnlineBookingService::class);
    }

    /** @return list<BookingOutcome> */
    private function outcomes(): array
    {
        return app(BookingOutcomes::class)->for($this->patient->fresh())
            ->map(fn (Outcome $outcome) => $outcome->outcome)
            ->all();
    }

    /*
    |--------------------------------------------------------------------------
    | Outcomes
    |--------------------------------------------------------------------------
    */

    public function test_a_cancel_five_hours_or_more_ahead_is_early(): void
    {
        $this->cancel('2026-11-05 21:00', '2026-11-05 16:00');

        $this->assertSame([BookingOutcome::EARLY_CANCEL], $this->outcomes());
    }

    public function test_a_cancel_under_five_hours_ahead_is_late(): void
    {
        $this->cancel('2026-11-05 21:00', '2026-11-05 16:01');

        $this->assertSame([BookingOutcome::LATE_CANCEL], $this->outcomes());
    }

    public function test_cancels_by_the_clinic_say_nothing_about_her(): void
    {
        $this->cancel('2026-11-05 21:00', '2026-11-05 20:00', CancelReason::CLINIC);
        $this->cancel('2026-11-06 21:00', '2026-11-06 20:00', CancelReason::EMERGENCY);

        $this->assertSame([], $this->outcomes());
    }

    /** Cancel, then book again minutes later: she changed her time, she did not drop the slot. */
    public function test_a_cancel_followed_by_a_new_booking_is_not_counted(): void
    {
        $this->cancel('2026-11-05 22:40', '2026-11-05 20:00');

        Booking::factory()->forClinic($this->clinic)
            ->at(Carbon::parse('2026-11-05 23:00', 'Africa/Cairo'))
            ->create([
                'patient_id' => $this->patient->id,
                'created_at' => Carbon::parse('2026-11-05 20:05', 'Africa/Cairo'),
            ]);

        $this->assertSame([], $this->outcomes());
    }

    public function test_a_finished_visit_is_attended(): void
    {
        $this->attended('2026-11-05 21:00');

        $this->assertSame([BookingOutcome::ATTENDED], $this->outcomes());
    }

    /*
    |--------------------------------------------------------------------------
    | Pauses
    |--------------------------------------------------------------------------
    */

    public function test_a_late_cancel_pauses_her_for_48_hours(): void
    {
        $this->cancel('2026-11-10 14:00', '2026-11-10 11:00');

        $until = $this->service()->pausedUntil($this->patient->fresh());
        $this->assertSame('2026-11-12 11:00', $until?->format('Y-m-d H:i'));
        $this->assertTrue($this->service()->isHeldBack($this->patient->fresh()));
        $this->assertFalse($this->service()->isBlocked($this->patient->fresh()));
    }

    public function test_an_early_cancel_does_not_pause_her(): void
    {
        $this->cancel('2026-11-11 21:00', '2026-11-10 11:00');

        $this->assertNull($this->service()->pausedUntil($this->patient->fresh()));
    }

    public function test_a_no_show_pauses_her_for_72_hours_from_the_visit(): void
    {
        $this->noShow('2026-11-09 20:00');

        $this->assertSame('2026-11-12 20:00', $this->service()->pausedUntil($this->patient->fresh())?->format('Y-m-d H:i'));
    }

    public function test_a_pause_ends_on_its_own(): void
    {
        $this->cancel('2026-11-07 14:00', '2026-11-07 11:00');

        $this->assertNull($this->service()->pausedUntil($this->patient->fresh()));
    }

    public function test_a_third_early_cancel_inside_14_days_pauses_her(): void
    {
        $this->cancel('2026-11-03 21:00', '2026-11-01 10:00');
        $this->cancel('2026-11-06 21:00', '2026-11-04 10:00');
        $this->assertNull($this->service()->pausedUntil($this->patient->fresh()));

        $this->cancel('2026-11-12 21:00', '2026-11-10 10:00');

        $this->assertSame('2026-11-12 10:00', $this->service()->pausedUntil($this->patient->fresh())?->format('Y-m-d H:i'));
    }

    public function test_three_early_cancels_spread_over_more_than_14_days_do_not_pause(): void
    {
        $this->cancel('2026-10-23 21:00', '2026-10-21 10:00');
        $this->cancel('2026-11-03 21:00', '2026-11-01 10:00');
        $this->cancel('2026-11-12 21:00', '2026-11-10 10:00');

        $this->assertNull($this->service()->pausedUntil($this->patient->fresh()));
    }

    public function test_nothing_pauses_at_a_clinic_with_the_rules_off(): void
    {
        $this->clinic->update(['no_show_block_enabled' => false]);
        $this->cancel('2026-11-10 14:00', '2026-11-10 11:00');

        $this->assertFalse($this->service()->isHeldBack($this->patient->fresh()));
    }

    public function test_the_clinic_allowing_her_ends_a_pause(): void
    {
        $this->cancel('2026-11-10 14:00', '2026-11-10 11:00');

        $this->service()->allow($this->patient->fresh());

        $this->assertNull($this->service()->pausedUntil($this->patient->fresh()));
    }

    /*
    |--------------------------------------------------------------------------
    | Points and the ban
    |--------------------------------------------------------------------------
    */

    /** 2 + 1 + 1 = 4 points. */
    public function test_one_no_show_and_two_late_cancels_block_her(): void
    {
        $this->noShow('2026-10-20 20:00');
        $this->cancel('2026-10-27 21:00', '2026-10-27 20:00');
        $this->assertFalse($this->service()->isBlocked($this->patient->fresh()));

        $this->cancel('2026-11-03 21:00', '2026-11-03 20:00');

        $patient = $this->patient->fresh();
        $this->assertSame(4, $this->service()->points($patient));
        $this->assertTrue($this->service()->isBlocked($patient));
        $this->assertSame(OnlineBookingBlockReason::POINTS, $patient->online_booking_block_reason);
    }

    public function test_three_late_cancels_do_not_block(): void
    {
        $this->cancel('2026-10-20 21:00', '2026-10-20 20:00');
        $this->cancel('2026-10-27 21:00', '2026-10-27 20:00');
        $this->cancel('2026-11-03 21:00', '2026-11-03 20:00');

        $this->assertSame(3, $this->service()->points($this->patient->fresh()));
        $this->assertFalse($this->service()->isBlocked($this->patient->fresh()));
    }

    public function test_early_cancels_cost_no_points(): void
    {
        $this->cancel('2026-10-22 21:00', '2026-10-20 10:00');
        $this->cancel('2026-10-29 21:00', '2026-10-27 10:00');

        $this->assertSame(0, $this->service()->points($this->patient->fresh()));
    }

    /** Two visits in a row, booked by the clinic and attended, lift a ban the rules set. */
    public function test_two_attended_clinic_visits_lift_the_ban(): void
    {
        $this->noShow('2026-10-20 20:00');
        $this->noShow('2026-10-27 20:00');
        $this->assertTrue($this->service()->isBlocked($this->patient->fresh()));

        $this->attended('2026-11-03 20:00');
        $this->assertTrue($this->service()->isBlocked($this->patient->fresh()));

        $this->attended('2026-11-08 20:00');

        $patient = $this->patient->fresh();
        $this->assertFalse($this->service()->isBlocked($patient));
        // What came before the lift no longer counts.
        $this->assertSame(0, $this->service()->points($patient));
    }

    public function test_visits_she_booked_online_do_not_lift_the_ban(): void
    {
        $this->noShow('2026-10-20 20:00');
        $this->noShow('2026-10-27 20:00');

        $this->attended('2026-11-03 20:00', BookingSource::PATIENT_WEB);
        $this->attended('2026-11-08 20:00', BookingSource::PATIENT_WEB);

        $this->assertTrue($this->service()->isBlocked($this->patient->fresh()));
    }

    public function test_a_hand_block_never_lifts_on_its_own(): void
    {
        $this->service()->block($this->patient);

        $this->attended('2026-11-03 20:00');
        $this->attended('2026-11-08 20:00');

        $this->assertSame(OnlineBookingBlockReason::MANUAL, $this->patient->fresh()->online_booking_block_reason);
    }

    /** The lift clears the ban the rules set, never a hand block on a linked file. */
    public function test_the_lift_keeps_a_hand_block_on_a_linked_file(): void
    {
        $other = Patient::factory()->create([
            'clinic_id' => $this->clinic->id,
            'phone' => '+201012225599',
        ]);
        $this->service()->block($other);

        $this->noShow('2026-10-20 20:00');
        $this->noShow('2026-10-27 20:00');
        $this->assertTrue($this->service()->isBlocked($this->patient->fresh()));
        $this->assertSame(OnlineBookingBlockReason::POINTS, $this->patient->fresh()->online_booking_block_reason);

        // The clinic later finds the two files are the same person.
        app(PatientLinks::class)->link($this->patient, $other);

        $this->attended('2026-11-03 20:00');
        $this->attended('2026-11-08 20:00');

        $this->assertNull($this->patient->fresh()->online_booking_blocked_at);
        $this->assertSame(OnlineBookingBlockReason::MANUAL, $other->fresh()->online_booking_block_reason);
        $this->assertTrue($this->service()->isBlocked($this->patient->fresh()));
    }

    public function test_the_secretary_can_pick_clinic_cancelled(): void
    {
        $this->assertContains(CancelReason::CLINIC, CancelReason::selectable());
    }
}
