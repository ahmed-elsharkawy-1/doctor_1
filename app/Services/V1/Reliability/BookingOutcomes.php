<?php

namespace App\Services\V1\Reliability;

use App\Enums\BookingOutcome;
use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Clinic;
use App\Models\Patient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A patient's history, read as outcomes: attended, early cancel, late cancel,
 * no-show. Every reliability rule (pauses, points, the ban, later the class)
 * counts these, so they are worked out in one place and never stored.
 *
 * What does not count, because it says nothing about her:
 *  - a cancel by the clinic: postponed or cancelled days (`emergency`), the
 *    secretary's «العيادة ألغت», a visit left half-way (`incomplete`);
 *  - a cancel followed within minutes by a new booking: a change of time or
 *    visit type, not a real cancel;
 *  - a booking still open.
 *
 * Times: `start_at`, `cancelled_at` and `completed_at` hold the clinic's wall
 * clock, `created_at` the app's. Everything here is compared on the clinic's.
 */
final class BookingOutcomes
{
    public function __construct(
        private readonly PatientLinks $links,
    ) {}

    /**
     * Every counted booking, oldest first.
     *
     * `at` is when it happened for the pause rules (the visit's time for a
     * no-show, the moment of the cancel for a cancel); `closed_at` is when it
     * was recorded, which is what a clinic's lift is compared against.
     *
     * @return Collection<int, Outcome>
     */
    public function for(Patient $patient): Collection
    {
        return $this->forPatients($patient->clinic, [$patient->id])[$patient->id];
    }

    /**
     * The same for many patients of one clinic, in one query — a day's list.
     * Each patient's history includes every file linked to hers
     * (PatientLinks): one person, however many numbers.
     *
     * @param  iterable<int>  $patientIds
     * @return array<int, Collection<int, Outcome>> keyed by patient id; every id present
     */
    public function forPatients(Clinic $clinic, iterable $patientIds): array
    {
        $groups = $this->links->groupsFor($clinic->id, $patientIds);
        $timezone = $clinic->timezone ?? config('app.timezone');

        $byPatient = $clinic->bookings()
            ->whereIn('patient_id', collect($groups)->flatten()->unique()->values())
            ->orderBy('visit_date')
            ->orderBy('start_at')
            ->get()
            ->groupBy('patient_id');

        return collect($groups)->map(function (array $group) use ($byPatient, $timezone): Collection {
            $bookings = collect($group)
                ->flatMap(fn (int $id) => $byPatient->get($id, collect()))
                ->sortBy(fn (Booking $booking): string => $booking->visit_date->toDateString().' '.$booking->start_at?->format('H:i:s'))
                ->values();

            return $this->fromBookings($bookings, $timezone);
        })->all();
    }

    /**
     * @param  Collection<int, Booking>  $bookings  one person's (all her linked files), oldest first
     * @return Collection<int, Outcome>
     */
    private function fromBookings(Collection $bookings, string $timezone): Collection
    {
        return $bookings
            ->map(fn (Booking $booking): ?Outcome => $this->read($booking, $bookings, $timezone))
            ->filter()
            ->values();
    }

    /** @param  Collection<int, Booking>  $siblings  the patient's other bookings */
    private function read(Booking $booking, Collection $siblings, string $timezone): ?Outcome
    {
        $start = $this->startOf($booking, $timezone);

        return match ($booking->status) {
            BookingStatus::DONE => new Outcome(
                $booking,
                BookingOutcome::ATTENDED,
                $start,
                $booking->completed_at === null ? $start : $this->wall($booking->completed_at, $timezone),
            ),

            BookingStatus::NO_SHOW => new Outcome(
                $booking,
                BookingOutcome::NO_SHOW,
                $start,
                $booking->cancelled_at === null ? $start : $this->wall($booking->cancelled_at, $timezone),
            ),

            BookingStatus::CANCELLED => $this->cancel($booking, $siblings, $start, $timezone),

            default => null,
        };
    }

    /** @param  Collection<int, Booking>  $siblings */
    private function cancel(Booking $booking, Collection $siblings, Carbon $start, string $timezone): ?Outcome
    {
        // Cancelled before reasons were recorded: taken as the patient's.
        if ($booking->cancel_reason !== null && ! $booking->cancel_reason->isPatients()) {
            return null;
        }

        $cancelledAt = $booking->cancelled_at === null ? $start : $this->wall($booking->cancelled_at, $timezone);

        if ($this->wasRebooked($booking, $siblings, $cancelledAt, $timezone)) {
            return null;
        }

        $lateFrom = $start->copy()->subHours($this->lateCancelHours());

        return new Outcome(
            $booking,
            $cancelledAt->gt($lateFrom) ? BookingOutcome::LATE_CANCEL : BookingOutcome::EARLY_CANCEL,
            $cancelledAt,
            $cancelledAt,
        );
    }

    /**
     * Another booking made within minutes of this cancel, either side: the
     * patient changed her time or visit type. The secretary sometimes books
     * the new one first, the public page only after the cancel.
     *
     * @param  Collection<int, Booking>  $siblings
     */
    private function wasRebooked(Booking $booking, Collection $siblings, Carbon $cancelledAt, string $timezone): bool
    {
        $minutes = (int) config('clinic.self_booking.reliability.rebooked_within_minutes');

        return $siblings->contains(function (Booking $other) use ($booking, $cancelledAt, $timezone, $minutes): bool {
            if ($other->id === $booking->id || $other->created_at === null) {
                return false;
            }

            $made = $other->created_at->copy()->setTimezone($timezone);

            return abs($made->diffInMinutes($cancelledAt, false)) <= $minutes;
        });
    }

    public function lateCancelHours(): int
    {
        return max(0, (int) config('clinic.self_booking.reliability.late_cancel_hours'));
    }

    private function startOf(Booking $booking, string $timezone): Carbon
    {
        return $booking->start_at === null
            ? Carbon::parse($booking->visit_date->toDateString(), $timezone)
            : $this->wall($booking->start_at, $timezone);
    }

    /** A stored wall-clock time, as the clinic's time. */
    private function wall(Carbon $stored, string $timezone): Carbon
    {
        return Carbon::parse($stored->format('Y-m-d H:i:s'), $timezone);
    }
}
