<?php

namespace Tests\Feature\Booking;

use App\Enums\BookingStatus;
use App\Enums\DayOfWeek;
use App\Livewire\App\NewBooking;
use App\Models\Booking;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\QueueDisplay;
use App\Models\VisitType;
use App\Services\V1\Booking\Slot;
use App\Services\V1\Booking\SlotAvailabilityService;
use App\Services\V1\Displays\QueueDisplayService;
use App\Services\V1\Patients\OnlineBookingService;
use App\Services\V1\Queue\QueuePositionService;
use App\Services\V1\Reliability\CallList;
use App\Services\V1\Reliability\SharedSlots;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Concerns\InteractsWithClinic;
use Tests\TestCase;

/**
 * Smart overbooking (booking reliability, Phase 5): a risky patient's slot
 * takes a second booking, within the spacing rules and the daily cap, and
 * the pair is one place in the line.
 */
class OverbookingTest extends TestCase
{
    use InteractsWithClinic, RefreshDatabase;

    private const DAY = '2026-09-03';

    private VisitType $visitType;

    protected function setUp(): void
    {
        parent::setUp();

        // A Thursday, early: 09:00–13:00 in 20-minute slots.
        Carbon::setTestNow(Carbon::parse(self::DAY.' 08:00:00', 'Africa/Cairo'));

        $this->setUpClinic();
        $schedule = $this->clinic->scheduleFor(DayOfWeek::THURSDAY);
        $schedule->update(['is_open' => true]);
        $schedule->periods()->create(['start_time' => '09:00', 'end_time' => '13:00']);

        $this->visitType = $this->clinic->visitTypes()->firstOrFail();
        $this->visitType->update(['duration_minutes' => 20]);

        $this->clinic->update(['overbooking_enabled' => true, 'slot_step_minutes' => null]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** A patient whose last visit was a no-show: not committed. */
    private function risky(string $name = 'عزه السيد حسن'): Patient
    {
        $patient = Patient::factory()->create(['clinic_id' => $this->clinic->id, 'name' => $name]);
        $start = Carbon::parse('2026-08-20 10:00', 'Africa/Cairo');

        Booking::factory()->forClinic($this->clinic)->at($start)->noShow()->create([
            'patient_id' => $patient->id,
            'cancelled_at' => $start->copy()->setTime(23, 0),
            'created_at' => $start->copy()->subDays(3),
        ]);

        return $patient;
    }

    private function newcomer(string $name = 'مريم علي محمود'): Patient
    {
        return Patient::factory()->create(['clinic_id' => $this->clinic->id, 'name' => $name]);
    }

    private function bookAt(Patient $patient, string $time, array $attributes = []): Booking
    {
        return Booking::factory()->forClinic($this->clinic)
            ->at(Carbon::parse(self::DAY.' '.$time, 'Africa/Cairo'))
            ->create($attributes + ['patient_id' => $patient->id, 'visit_type_id' => $this->visitType->id]);
    }

    private function slot(string $time): Slot
    {
        $availability = app(SlotAvailabilityService::class)->for($this->clinic->fresh(), Carbon::parse(self::DAY, 'Africa/Cairo'), $this->visitType);

        foreach ($availability->slots as $slot) {
            if ($slot->startAt->format('H:i') === $time) {
                return $slot;
            }
        }

        $this->fail("No slot at {$time}.");
    }

    private function bookThroughApi(string $time, string $name = 'سلمى محمد حسن', string $phone = '01033333333'): TestResponse
    {
        Sanctum::actingAs($this->owner);

        return $this->postJson(route('api.v1.bookings.store'), [
            'patient_name' => $name,
            'phone' => $phone,
            'visit_type_id' => $this->visitType->id,
            'date' => self::DAY,
            'start_time' => $time,
        ]);
    }

    public function test_a_risky_patients_slot_takes_a_second_booking(): void
    {
        $host = $this->bookAt($this->risky(), '10:00');

        $slot = $this->slot('10:00');

        $this->assertTrue($slot->isAvailable);
        $this->assertSame($host->id, $slot->sharesWith);
    }

    public function test_it_is_off_unless_the_clinic_turns_it_on(): void
    {
        $this->clinic->update(['overbooking_enabled' => false]);
        $this->bookAt($this->risky(), '10:00');

        $this->assertFalse($this->slot('10:00')->isAvailable);
    }

    public function test_a_reliable_or_new_patients_slot_stays_single(): void
    {
        $this->bookAt($this->newcomer(), '10:00');

        $this->assertFalse($this->slot('10:00')->isAvailable);
    }

    public function test_the_first_two_slots_of_a_period_never_open(): void
    {
        $this->bookAt($this->risky('عزه السيد حسن'), '09:00');
        $this->bookAt($this->risky('هدى السيد حسن'), '09:20');
        $this->bookAt($this->risky('منى السيد حسن'), '09:40');

        $this->assertFalse($this->slot('09:00')->isAvailable);
        $this->assertFalse($this->slot('09:20')->isAvailable);
        $this->assertTrue($this->slot('09:40')->isAvailable);
    }

    public function test_two_shared_slots_are_never_side_by_side(): void
    {
        $this->bookAt($this->risky('عزه السيد حسن'), '10:00');
        $this->bookAt($this->risky('هدى السيد حسن'), '10:20');
        $this->bookAt($this->risky('منى السيد حسن'), '10:40');

        $this->assertTrue($this->slot('10:00')->isAvailable);
        $this->assertFalse($this->slot('10:20')->isAvailable);
        $this->assertTrue($this->slot('10:40')->isAvailable);
    }

    public function test_the_daily_cap_counts_pairs_already_booked(): void
    {
        $this->clinic->update(['overbooking_daily_cap' => 1]);
        $this->bookAt($this->risky('عزه السيد حسن'), '10:00');
        $this->bookAt($this->risky('هدى السيد حسن'), '11:00');

        $this->assertTrue($this->slot('10:00')->isAvailable);
        $this->assertFalse($this->slot('11:00')->isAvailable);

        $this->bookThroughApi('10:00')->assertCreated();

        $this->assertFalse($this->slot('10:00')->isAvailable);
        $this->assertFalse($this->slot('11:00')->isAvailable);
    }

    /** The cap is the day's: a pair already seen still used its place. */
    public function test_a_pair_already_seen_still_counts_towards_the_cap(): void
    {
        $this->clinic->update(['overbooking_daily_cap' => 1]);
        $host = $this->bookAt($this->risky('عزه السيد حسن'), '10:00', ['status' => BookingStatus::DONE]);
        $this->bookAt($this->newcomer(), '10:00', ['status' => BookingStatus::DONE, 'shares_slot_with' => $host->id]);
        $this->bookAt($this->risky('هدى السيد حسن'), '11:00');

        $this->assertFalse($this->slot('11:00')->isAvailable);
    }

    public function test_a_cancelled_pair_gives_its_place_back(): void
    {
        $this->clinic->update(['overbooking_daily_cap' => 1]);
        $host = $this->bookAt($this->risky('عزه السيد حسن'), '10:00', ['status' => BookingStatus::DONE]);
        $this->bookAt($this->newcomer(), '10:00', ['status' => BookingStatus::CANCELLED, 'shares_slot_with' => $host->id]);
        $this->bookAt($this->risky('هدى السيد حسن'), '11:00');

        $this->assertTrue($this->slot('11:00')->isAvailable);
    }

    /** Two branches run side by side: a pair at one is no neighbour at the other. */
    public function test_a_pair_at_another_branch_is_no_neighbour(): void
    {
        $other = Branch::factory()->create(['clinic_id' => $this->clinic->id]);
        $schedule = $other->scheduleFor(DayOfWeek::THURSDAY)
            ?? $other->schedules()->create(['clinic_id' => $this->clinic->id, 'day_of_week' => DayOfWeek::THURSDAY->value]);
        $schedule->update(['is_open' => true]);
        $schedule->periods()->create(['start_time' => '14:00', 'end_time' => '18:00']);

        $host = $this->bookAt($this->risky('عزه السيد حسن'), '12:40');
        $this->bookAt($this->newcomer(), '12:40', ['shares_slot_with' => $host->id]);
        $there = $this->bookAt($this->risky('هدى السيد حسن'), '16:00', ['branch_id' => $other->id]);

        $open = app(SharedSlots::class)->openFor($this->clinic->fresh(), Carbon::parse(self::DAY, 'Africa/Cairo'), $other);

        $this->assertSame([self::DAY.' 16:00:00' => $there->id], $open);
    }

    public function test_a_banned_patients_slot_opens(): void
    {
        $banned = $this->newcomer('عزه السيد حسن');
        app(OnlineBookingService::class)->block($banned);
        $this->bookAt($banned, '10:00');

        $this->assertTrue($this->slot('10:00')->isAvailable);
    }

    public function test_the_second_booking_is_stored_as_sharing_and_a_third_is_refused(): void
    {
        $host = $this->bookAt($this->risky(), '10:00');

        $second = $this->bookThroughApi('10:00')->assertCreated()->json('data.id');

        $this->assertSame($host->id, Booking::find($second)->shares_slot_with);

        $this->bookThroughApi('10:00', 'نادية محمد حسن', '01044444444')
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'SLOT_UNAVAILABLE');
    }

    public function test_a_longer_visit_that_would_run_into_the_next_booking_is_not_offered(): void
    {
        $this->clinic->update(['slot_step_minutes' => 20]);
        $this->bookAt($this->risky(), '10:00');
        $this->bookAt($this->newcomer(), '10:20');

        $long = VisitType::factory()->create(['clinic_id' => $this->clinic->id, 'duration_minutes' => 40, 'is_active' => true]);
        $availability = app(SlotAvailabilityService::class)->for($this->clinic->fresh(), Carbon::parse(self::DAY, 'Africa/Cairo'), $long);
        $slot = collect($availability->slots)->first(fn (Slot $slot): bool => $slot->startAt->format('H:i') === '10:00');

        $this->assertFalse($slot->isAvailable);
    }

    public function test_a_pair_is_one_place_in_the_line(): void
    {
        $host = $this->bookAt($this->risky(), '10:00');
        $second = $this->bookAt($this->newcomer(), '10:00', ['shares_slot_with' => $host->id]);
        $after = $this->bookAt($this->newcomer('نادية محمد حسن'), '10:20');

        $positions = app(QueuePositionService::class);

        $this->assertSame(0, $positions->for($host)->ahead);
        $this->assertSame(0, $positions->for($second)->ahead);
        $this->assertSame(1, $positions->for($after)->ahead);
        $this->assertSame(2, $positions->for($after)->total);
    }

    public function test_a_pair_stays_one_place_while_one_of_them_is_with_the_doctor(): void
    {
        $host = $this->bookAt($this->risky(), '10:00', ['status' => BookingStatus::WITH_DOCTOR]);
        $second = $this->bookAt($this->newcomer(), '10:00', ['status' => BookingStatus::ARRIVED, 'shares_slot_with' => $host->id]);
        $after = $this->bookAt($this->newcomer('نادية محمد حسن'), '10:20');

        $positions = app(QueuePositionService::class);

        $this->assertSame(2, $positions->for($second)->total);
        $this->assertSame(2, $positions->for($after)->total);
    }

    public function test_when_the_first_cancels_the_second_stands_alone(): void
    {
        $host = $this->bookAt($this->risky(), '10:00');
        $second = $this->bookAt($this->newcomer(), '10:00', ['shares_slot_with' => $host->id]);
        $after = $this->bookAt($this->newcomer('نادية محمد حسن'), '10:20');

        $host->update(['status' => BookingStatus::CANCELLED, 'cancelled_at' => now()]);

        $this->assertSame(1, app(QueuePositionService::class)->for($after->fresh())->ahead);
        $this->assertSame(0, app(QueuePositionService::class)->for($second->fresh())->ahead);
        // The slot is the second patient's alone now, and she is no risk.
        $this->assertFalse($this->slot('10:00')->isAvailable);
    }

    public function test_the_tv_shows_a_pair_on_one_row(): void
    {
        $host = $this->bookAt($this->risky(), '10:00');
        $this->bookAt($this->newcomer(), '10:00', ['shares_slot_with' => $host->id]);
        $this->bookAt($this->newcomer('نادية محمد حسن'), '10:20');

        $display = QueueDisplay::query()->create([
            'clinic_id' => $this->clinic->id,
            'branch_id' => $this->clinic->firstBranchId(),
            'name' => 'TV',
        ]);

        $board = app(QueueDisplayService::class)->board($display);

        $this->assertSame(2, $board['waiting']);
        $this->assertCount(2, $board['next'][0]);
        $this->assertCount(1, $board['next'][1]);
    }

    public function test_the_secretary_sees_the_slot_marked_shared(): void
    {
        $this->bookAt($this->risky(), '10:00');

        Livewire::actingAs($this->secretary)->test(NewBooking::class)
            ->set('visitTypeId', $this->visitType->id)
            ->set('date', self::DAY)
            ->assertSeeHtml('data-shared-slot');
    }

    public function test_the_calls_screen_notes_a_shared_slot(): void
    {
        $host = $this->bookAt($this->risky(), '10:00');
        $this->bookAt($this->newcomer(), '10:00', ['shares_slot_with' => $host->id]);

        $rows = collect(app(CallList::class)->for($this->clinic, $this->clinic->firstBranch(), Carbon::parse(self::DAY, 'Africa/Cairo')))->flatten();

        $this->assertCount(2, $rows->filter(fn ($row): bool => in_array('shared_slot', $row->notes, true)));
    }
}
