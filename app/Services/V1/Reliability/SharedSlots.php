<?php

namespace App\Services\V1\Reliability;

use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Enums\DayOfWeek;
use App\Enums\PatientClass;
use App\Models\Booking;
use App\Models\Branch;
use App\Models\Clinic;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Smart overbooking (booking reliability, Phase 5): which booked slots take a
 * second booking, so a likely no-show does not leave a hole in the day.
 *
 * Decided on read, from the same signals as the calls screen. A slot opens
 * when its booking is a normal one whose patient is not committed, banned,
 * or has a possible duplicate file, and:
 *
 *  - it is not one of the first slots of its period (skip_first_slots): a
 *    pair there makes the whole evening late if both come;
 *  - the booking before it and the one after it at the same branch are not
 *    shared, so two pairs never sit side by side;
 *  - the day has not reached the clinic's cap. Every pair booked that day
 *    counts, seen or not (only a cancelled one gives its place back), then
 *    the earliest risky slots take what is left.
 *
 * A pair is the second booking pointing at the first (`shares_slot_with`)
 * on the same start. If the first is cancelled or moved, the second simply
 * stands alone.
 */
final class SharedSlots
{
    public function __construct(
        private readonly PatientClassifier $classifier,
        private readonly PatientLinks $links,
    ) {}

    /**
     * The slots at this branch that take a second booking now, by their
     * clinic-local start ('Y-m-d H:i:s'), each with the booking it would
     * share. Empty when the clinic has overbooking off.
     *
     * @param  Carbon  $date  the clinic day
     * @return array<string, int>
     */
    public function openFor(Clinic $clinic, Carbon $date, Branch $branch, ?int $ignoreBookingId = null): array
    {
        $cap = $clinic->overbookingCap();

        if ($cap === 0) {
            return [];
        }

        // The cap is the doctor's day, across branches; the slots asked for
        // are one branch's.
        $open = $this->compute($clinic, $date, $cap, $ignoreBookingId);

        return array_map(fn (array $slot): int => $slot['host'], array_filter($open, fn (array $slot): bool => $slot['branch'] === $branch->id));
    }

    /**
     * The booking each of these shares its slot with, when the pair still
     * stands: the first is still booked, on the same start.
     *
     * @param  Collection<int, Booking>  $bookings  one day's bookings
     * @return array<int, int> second booking id => first booking id, both ways
     */
    public static function partners(Collection $bookings): array
    {
        $byId = $bookings->keyBy('id');
        $partners = [];

        foreach ($bookings as $booking) {
            $host = $booking->shares_slot_with === null ? null : $byId->get($booking->shares_slot_with);

            // A pair stands while both are still to be seen (or being seen).
            if ($host !== null && self::sameStart($host, $booking)
                && in_array($host->status, BookingStatus::inQueue(), true)
                && in_array($booking->status, BookingStatus::inQueue(), true)) {
                $partners[$booking->id] = $host->id;
                $partners[$host->id] = $booking->id;
            }
        }

        return $partners;
    }

    /**
     * @return array<string, array{host: int, branch: int}>
     */
    private function compute(Clinic $clinic, Carbon $date, int $cap, ?int $ignoreBookingId): array
    {
        $bookings = $clinic->bookings()
            ->onDate($date->toDateString())
            ->occupyingSlot()
            ->where('booking_kind', BookingKind::NORMAL)
            ->whereNotNull('start_at')
            ->when($ignoreBookingId !== null, fn ($query) => $query->whereKeyNot($ignoreBookingId))
            ->with(['patient', 'branch'])
            ->orderBy('start_at')
            ->orderBy('id')
            ->get();

        if ($bookings->isEmpty()) {
            return [];
        }

        // The cap is the day's: a pair already seen (or missed) still used
        // one of its places.
        $used = $this->pairsBooked($clinic, $date, $ignoreBookingId);

        if ($used >= $cap) {
            return [];
        }

        $partners = self::partners($bookings);

        // One place per pair: the second of a pair is not a place of its own.
        $places = $bookings
            ->reject(fn (Booking $booking): bool => isset($partners[$booking->id]) && $booking->shares_slot_with === $partners[$booking->id])
            ->values();

        $shared = [];

        foreach ($places as $index => $booking) {
            if (isset($partners[$booking->id])) {
                $shared[$index] = true;
            }
        }

        // Each place's neighbours in the line of its own branch: two branches
        // run side by side, and a booking at the other is no neighbour.
        $previous = [];
        $next = [];
        $last = [];

        foreach ($places as $index => $booking) {
            $branchId = (int) $booking->branch_id;

            if (isset($last[$branchId])) {
                $previous[$index] = $last[$branchId];
                $next[$last[$branchId]] = $index;
            }

            $last[$branchId] = $index;
        }

        $risky = $this->risky($clinic, $places->reject(fn (Booking $booking, int $index): bool => isset($shared[$index])));
        $periods = [];
        $skip = (int) config('clinic.self_booking.reliability.overbooking.skip_first_slots');
        $step = (int) $clinic->slot_step_minutes;

        $open = [];

        foreach ($places as $index => $booking) {
            if ($used + count($open) >= $cap) {
                break;
            }

            if (isset($shared[$index]) || ! isset($risky[$booking->id])
                || isset($shared[$previous[$index] ?? -1]) || isset($shared[$next[$index] ?? -1])) {
                continue;
            }

            $start = $this->clinicTime($clinic, $booking->start_at);
            $branchId = (int) $booking->branch_id;
            $periods[$branchId] ??= $booking->branch === null ? [] : $this->periods($clinic, $date, $booking->branch);
            $periodStart = $this->periodStart($periods[$branchId], $start);

            // A booking left outside the hours.
            if ($periodStart === null) {
                continue;
            }

            $slotMinutes = max(1, $step ?: $booking->duration_minutes);

            if ($start->lessThan($periodStart->copy()->addMinutes($skip * $slotMinutes))) {
                continue;
            }

            $shared[$index] = true;
            $open[$start->format('Y-m-d H:i:s')] = ['host' => $booking->id, 'branch' => $branchId];
        }

        return $open;
    }

    /**
     * Pairs booked on this day, whatever has happened to them since: the
     * second booking points at the first on the same start, and neither was
     * cancelled.
     */
    private function pairsBooked(Clinic $clinic, Carbon $date, ?int $ignoreBookingId): int
    {
        $day = $clinic->bookings()
            ->onDate($date->toDateString())
            ->where('status', '!=', BookingStatus::CANCELLED)
            ->when($ignoreBookingId !== null, fn ($query) => $query->whereKeyNot($ignoreBookingId))
            ->get(['id', 'start_at', 'shares_slot_with'])
            ->keyBy('id');

        return $day
            ->filter(function (Booking $booking) use ($day): bool {
                $host = $booking->shares_slot_with === null ? null : $day->get($booking->shares_slot_with);

                return $host !== null && self::sameStart($host, $booking);
            })
            ->count();
    }

    /**
     * Not committed, banned (on her own file or a linked one), or a possible
     * duplicate file: the calls screen's "high" signals.
     *
     * @param  Collection<int, Booking>  $bookings
     * @return array<int, true> by booking id
     */
    private function risky(Clinic $clinic, Collection $bookings): array
    {
        $patients = $bookings->pluck('patient')->filter()->unique('id')->values();

        if ($patients->isEmpty()) {
            return [];
        }

        $records = $this->classifier->forPatients($clinic, $patients->pluck('id'));
        $matches = $this->links->possibleMatchesFor($clinic, $patients);
        $groups = $this->links->groupsFor($clinic->id, $patients->pluck('id'));
        $banned = array_flip($clinic->patients()
            ->whereIn('id', collect($groups)->flatten()->unique()->values())
            ->whereNotNull('online_booking_blocked_at')
            ->pluck('id')
            ->all());

        $riskyPatients = $patients
            ->filter(fn ($patient): bool => $records[$patient->id]->class === PatientClass::NOT_COMMITTED
                || isset($matches[$patient->id])
                || array_intersect_key(array_flip($groups[$patient->id] ?? [$patient->id]), $banned) !== [])
            ->pluck('id')
            ->flip();

        return $bookings
            ->filter(fn (Booking $booking): bool => $riskyPatients->has($booking->patient_id))
            ->mapWithKeys(fn (Booking $booking): array => [$booking->id => true])
            ->all();
    }

    /**
     * @return list<array{0: Carbon, 1: Carbon}>
     */
    private function periods(Clinic $clinic, Carbon $date, Branch $branch): array
    {
        $schedule = $branch->scheduleFor(DayOfWeek::fromDate($date));

        if ($schedule === null || ! $schedule->is_open) {
            return [];
        }

        return $schedule->periods
            ->map(fn ($period): array => $period->boundsOn($date, $clinic->timezone))
            ->all();
    }

    /**
     * @param  list<array{0: Carbon, 1: Carbon}>  $periods
     */
    private function periodStart(array $periods, Carbon $start): ?Carbon
    {
        foreach ($periods as [$opens, $closes]) {
            if ($start->greaterThanOrEqualTo($opens) && $start->lessThan($closes)) {
                return $opens;
            }
        }

        return null;
    }

    private static function sameStart(Booking $a, Booking $b): bool
    {
        return $a->start_at !== null && $b->start_at !== null
            && $a->start_at->format('Y-m-d H:i:s') === $b->start_at->format('Y-m-d H:i:s');
    }

    /** Stored times are the clinic's wall clock (SlotAvailabilityService). */
    private function clinicTime(Clinic $clinic, Carbon $stored): Carbon
    {
        return Carbon::parse($stored->format('Y-m-d H:i:s'), $clinic->timezone);
    }
}
