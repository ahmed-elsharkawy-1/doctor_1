<?php

namespace App\Services\V1\Booking;

use App\Enums\ApiErrorCode;
use App\Enums\DayOfWeek;
use App\Exceptions\ApiException;
use App\Models\Booking;
use App\Models\Branch;
use App\Models\Clinic;
use App\Models\ClinicSchedulePeriod;
use App\Models\SlotHold;
use App\Models\VisitType;
use App\Services\V1\Reliability\SharedSlots;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Turns a clinic's hours plus what is already booked into the list of start
 * times the secretary sees — SPEC §5.1.
 *
 * Returns the *full* annotated list, available and not, because the booking
 * screen greys out taken times rather than hiding them.
 *
 * Timezone convention: booking times are stored as the clinic's local wall
 * clock, and every comparison here re-attaches the clinic's timezone
 * explicitly. Nothing depends on config('app.timezone') — a clinic in another
 * timezone must not change how any of this behaves.
 */
class SlotAvailabilityService
{
    public function __construct(private readonly SharedSlots $shared) {}

    /**
     * @param  string|null  $holdToken  the caller's own slot hold. Everyone
     *                                  else's live holds read as taken; the
     *                                  caller's own does not, or they could
     *                                  not book the slot they are sitting on.
     * @param  Branch|null  $branch  whose hours and holidays decide the slots
     *                               (ELA-18); the clinic's first branch when
     *                               not given, the only one before branches
     */
    public function for(
        Clinic $clinic,
        Carbon $date,
        VisitType $visitType,
        ?int $ignoreBookingId = null,
        ?string $holdToken = null,
        ?Branch $branch = null,
    ): DayAvailability {
        $date = $this->clinicDate($clinic, $date);
        $branch = $this->branch($clinic, $branch);

        if (! $this->isWithinWindow($clinic, $date)) {
            return DayAvailability::closed($date, $visitType, ClosedReason::OUTSIDE_WINDOW);
        }

        if (! $branch->is_active) {
            return DayAvailability::closed($date, $visitType, ClosedReason::BRANCH_INACTIVE);
        }

        if ($branch->isClosedOn($date)) {
            return DayAvailability::closed($date, $visitType, ClosedReason::HOLIDAY);
        }

        $schedule = $branch->scheduleFor(DayOfWeek::fromDate($date));

        if ($schedule === null || ! $schedule->is_open) {
            return DayAvailability::closed($date, $visitType, ClosedReason::WEEKLY_CLOSED);
        }

        // Taken and held time is the doctor's, at every branch: one person
        // can't see two patients at once. Hours never overlap across branches
        // (ScheduleService), so this costs a branch nothing it could offer.
        $taken = $this->takenIntervals($clinic, $date, $ignoreBookingId)
            ->concat($this->heldIntervals($clinic, $date, $holdToken));

        // Smart overbooking: a risky patient's slot takes one more booking.
        $open = $this->shared->openFor($clinic, $date, $branch, $ignoreBookingId);

        $slots = [];

        foreach ($schedule->periods as $period) {
            foreach ($this->candidates($clinic, $date, $period, $visitType) as $candidate) {
                $free = ! $this->overlapsAnything($candidate['start'], $candidate['end'], $taken);
                $host = $free ? null : ($open[$candidate['start']->format('Y-m-d H:i:s')] ?? null);

                // Shared only if the new visit overlaps nothing but that booking.
                if ($host !== null && $this->overlapsAnything(
                    $candidate['start'],
                    $candidate['end'],
                    $taken->reject(fn (array $interval): bool => ($interval['booking'] ?? null) === $host),
                )) {
                    $host = null;
                }

                $slots[] = new Slot(
                    startAt: $candidate['start'],
                    endAt: $candidate['end'],
                    isAvailable: $free || $host !== null,
                    sharesWith: $host,
                );
            }
        }

        usort($slots, static fn (Slot $a, Slot $b): int => $a->startAt <=> $b->startAt);

        return DayAvailability::open($date, $visitType, $slots);
    }

    /**
     * Is this exact start time bookable? Used by the booking write path, which
     * must not trust a slot the client computed earlier.
     *
     * @param  Carbon  $date  the clinic day the slot belongs to — not always
     *                        the start's own date, once a period runs past
     *                        midnight
     */
    public function isBookable(Clinic $clinic, Carbon $date, Carbon $startAt, VisitType $visitType, ?int $ignoreBookingId = null, ?Branch $branch = null): bool
    {
        $availability = $this->for($clinic, $date, $visitType, $ignoreBookingId, branch: $branch);

        foreach ($availability->slots as $slot) {
            if ($slot->startAt->equalTo($startAt)) {
                return $slot->isAvailable;
            }
        }

        return false;
    }

    /**
     * The instant a slot's wall-clock start names on a clinic day.
     *
     * Slots travel as a date and an `HH:MM`, and the date is the clinic day,
     * not the calendar one: 01:00 on a Monday that runs 19:00–03:00 is 01:00
     * on Tuesday, booked under Monday. Nothing else on that day may start
     * before the overnight period closes (ScheduleService refuses it), so the
     * time is never ambiguous.
     */
    public function startAt(Clinic $clinic, string $date, string $time, ?Branch $branch = null): Carbon
    {
        $day = Carbon::parse($date, $clinic->timezone)->startOfDay();
        $time = substr($time, 0, 5);

        $overnight = $this->branch($clinic, $branch)->scheduleFor(DayOfWeek::fromDate($day))?->overnightPeriod();
        $startsOn = $overnight !== null && $time < $overnight->endTime() ? $day->copy()->addDay() : $day;

        return Carbon::parse($startsOn->toDateString().' '.$time, $clinic->timezone);
    }

    public function closedReasonFor(Clinic $clinic, Carbon $date, VisitType $visitType, ?Branch $branch = null): ?ClosedReason
    {
        return $this->for($clinic, $date, $visitType, branch: $branch)->closedReason;
    }

    /**
     * A rolling window from today — `booking_window_days` inclusive of today,
     * so 7 means today plus the next six days (SPEC decision #12).
     *
     * Compared as calendar dates, not instants: "is this day in the window" is
     * a question about the clinic's calendar, and an instant comparison would
     * answer it differently depending on the caller's timezone.
     */
    public function isWithinWindow(Clinic $clinic, Carbon $date): bool
    {
        $today = $this->today($clinic);
        $lastDay = $today->copy()->addDays($clinic->booking_window_days - 1);

        $day = $date->toDateString();

        return $day >= $today->toDateString() && $day <= $lastDay->toDateString();
    }

    /**
     * The same calendar day, anchored at midnight in the clinic's timezone.
     */
    private function clinicDate(Clinic $clinic, Carbon $date): Carbon
    {
        return Carbon::parse($date->toDateString(), $clinic->timezone)->startOfDay();
    }

    /**
     * The clinic day, which lags the calendar while last night's overnight
     * period is still open — see Clinic::currentDay().
     */
    public function today(Clinic $clinic): Carbon
    {
        return $clinic->currentDay();
    }

    public function isHoliday(Clinic $clinic, Carbon $date, ?Branch $branch = null): bool
    {
        return $this->branch($clinic, $branch)->isClosedOn($date);
    }

    /**
     * The branch asked about, or the clinic's first, which is where every
     * clinic's hours lived before branches. A branch of another clinic is a
     * caller's mistake, never a fallback.
     */
    private function branch(Clinic $clinic, ?Branch $branch): Branch
    {
        if ($branch !== null) {
            if ($branch->clinic_id !== $clinic->id) {
                throw ApiException::make(ApiErrorCode::BRANCH_NOT_FOUND, __('settings.branch.not_found'), http: 404);
            }

            return $branch;
        }

        return $clinic->firstBranch();
    }

    /**
     * Every start time that fits wholly inside the period.
     *
     * A 30-minute procedure is not offered at 13:50 when the period ends at
     * 14:00 — the visit has to finish before the clinic closes. A period that
     * runs past midnight carries on into the next calendar date.
     *
     * @return list<array{start: Carbon, end: Carbon}>
     */
    private function candidates(Clinic $clinic, Carbon $date, ClinicSchedulePeriod $period, VisitType $visitType): array
    {
        // The clinic may have given this date its own length (Clinic::visitMinutesOn).
        $duration = $clinic->visitMinutesOn($date, $visitType);

        // The grid follows the visit unless the clinic has deliberately asked
        // for rolling start times. Stepping by anything shorter than the visit
        // offers overlapping start times — correct, since taking one removes
        // the others, but unreadable.
        $step = max(1, $clinic->slot_step_minutes ?: $duration);

        [$periodStart, $periodEnd] = $period->boundsOn($date, $clinic->timezone);

        // Compared as instants rather than "is this today": at 01:00 the
        // evening that began yesterday still has slots ahead and behind.
        $now = Carbon::now($clinic->timezone);

        $candidates = [];
        $cursor = $periodStart->copy();

        while (true) {
            $end = $cursor->copy()->addMinutes($duration);

            if ($end->greaterThan($periodEnd)) {
                break;
            }

            if ($cursor->greaterThan($now)) {
                $candidates[] = ['start' => $cursor->copy(), 'end' => $end];
            }

            $cursor->addMinutes($step);
        }

        return $candidates;
    }

    /**
     * Bookings that hold time on this date. Cancelled ones free their slot.
     *
     * @return Collection<int, array{start: Carbon, end: Carbon}>
     */
    private function takenIntervals(Clinic $clinic, Carbon $date, ?int $ignoreBookingId): Collection
    {
        return $clinic->bookings()
            ->onDate($date->toDateString())
            ->occupyingSlot()
            ->when($ignoreBookingId !== null, fn ($query) => $query->whereKeyNot($ignoreBookingId))
            ->get(['id', 'start_at', 'end_at'])
            ->map(fn (Booking $booking) => [
                'start' => $this->clinicTime($clinic, $booking->start_at),
                'end' => $this->clinicTime($clinic, $booking->end_at),
                'booking' => $booking->id,
            ]);
    }

    /**
     * Slots somebody is part way through booking.
     *
     * A hold is advisory — the day lock is still what decides a write — but it
     * has to read as taken here, or two people spend a minute each on a form
     * only one of them can finish.
     *
     * Expiry is answered by the query, never by a cleanup job: a lapsed hold
     * stops blocking its slot the moment it lapses.
     *
     * @return Collection<int, array{start: Carbon, end: Carbon}>
     */
    private function heldIntervals(Clinic $clinic, Carbon $date, ?string $holdToken): Collection
    {
        return SlotHold::query()
            ->where('clinic_id', $clinic->id)
            ->onDate($date->toDateString())
            ->live()
            ->notHeldBy($holdToken)
            ->get(['id', 'start_at', 'end_at'])
            ->map(fn (SlotHold $hold) => [
                'start' => $this->clinicTime($clinic, $hold->start_at),
                'end' => $this->clinicTime($clinic, $hold->end_at),
            ]);
    }

    /**
     * Stored times are the clinic's local wall clock. Eloquent hands them back
     * labelled with whatever config('app.timezone') happens to be, so the
     * clinic's timezone is re-attached here rather than converted — the wall
     * clock is the truth.
     */
    private function clinicTime(Clinic $clinic, Carbon $stored): Carbon
    {
        return Carbon::parse($stored->format('Y-m-d H:i:s'), $clinic->timezone);
    }

    /**
     * Half-open intervals: [start, end). A visit ending at 09:20 does not
     * collide with one starting at 09:20.
     *
     * @param  Collection<int, array{start: Carbon, end: Carbon}>  $taken
     */
    private function overlapsAnything(Carbon $start, Carbon $end, Collection $taken): bool
    {
        foreach ($taken as $interval) {
            if ($start->lessThan($interval['end']) && $end->greaterThan($interval['start'])) {
                return true;
            }
        }

        return false;
    }
}
