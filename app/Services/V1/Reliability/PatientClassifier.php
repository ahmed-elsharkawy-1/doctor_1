<?php

namespace App\Services\V1\Reliability;

use App\Enums\BookingOutcome;
use App\Enums\PatientClass;
use App\Models\Clinic;
use App\Models\Patient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Sorts patients into four classes from their last counted bookings:
 *
 *   reliability = attended ÷ (attended + late cancels + no-shows)
 *
 * over the last `classify_last` of them (early cancels left out: the pause
 * after repeated early cancels deals with those).
 *
 *   Very committed  3+ attended and 90% or more
 *   Committed       70% or more (also 90%+ with fewer than 3 visits)
 *   Not committed   under 70%
 *   New             nothing counted yet
 *
 * Read on every request, never stored: a visit marked done moves her class
 * at once, with nothing to recompute.
 */
final class PatientClassifier
{
    public function __construct(
        private readonly BookingOutcomes $outcomes,
    ) {}

    public function for(Patient $patient): Reliability
    {
        return $this->read($this->outcomes->for($patient), $patient->clinic->timezone ?? config('app.timezone'));
    }

    /**
     * Many patients of one clinic at once — a day's list.
     *
     * @param  iterable<int>  $patientIds
     * @return array<int, Reliability> keyed by patient id
     */
    public function forPatients(Clinic $clinic, iterable $patientIds): array
    {
        $timezone = $clinic->timezone ?? config('app.timezone');

        return array_map(
            fn (Collection $outcomes): Reliability => $this->read($outcomes, $timezone),
            $this->outcomes->forPatients($clinic, $patientIds),
        );
    }

    /** @param  Collection<int, Outcome>  $outcomes  oldest first */
    private function read(Collection $outcomes, string $timezone): Reliability
    {
        $last = max(1, (int) config('clinic.self_booking.reliability.classify_last'));

        $counted = $outcomes
            ->filter(fn (Outcome $outcome): bool => $outcome->outcome !== BookingOutcome::EARLY_CANCEL)
            ->sortBy(fn (Outcome $outcome) => $outcome->at->getTimestamp())
            ->values()
            ->slice(-$last)
            ->values();

        $from = $counted->first()?->at;
        $early = $outcomes->filter(
            fn (Outcome $outcome): bool => $outcome->outcome === BookingOutcome::EARLY_CANCEL
                && ($from === null || $outcome->at->gte($from)),
        )->count();

        $attended = $counted->filter(fn (Outcome $o): bool => $o->outcome === BookingOutcome::ATTENDED)->count();
        $total = $counted->count();
        $rate = $total === 0 ? null : (int) floor($attended * 100 / $total);

        return new Reliability(
            class: $this->classOf($attended, $rate),
            attended: $attended,
            noShows: $counted->filter(fn (Outcome $o): bool => $o->outcome === BookingOutcome::NO_SHOW)->count(),
            lateCancels: $counted->filter(fn (Outcome $o): bool => $o->outcome === BookingOutcome::LATE_CANCEL)->count(),
            earlyCancels: $early,
            rate: $rate,
            averageDelay: $this->averageDelay($counted, $timezone),
        );
    }

    private function classOf(int $attended, ?int $rate): PatientClass
    {
        return match (true) {
            $rate === null => PatientClass::NEW,
            $rate >= 90 && $attended >= 3 => PatientClass::VERY_COMMITTED,
            $rate >= 70 => PatientClass::COMMITTED,
            default => PatientClass::NOT_COMMITTED,
        };
    }

    /**
     * Minutes between her time and her arrival, averaged over the visits
     * that recorded one. Both are the clinic's wall clock.
     *
     * @param  Collection<int, Outcome>  $counted
     */
    private function averageDelay(Collection $counted, string $timezone): ?int
    {
        $delays = $counted
            ->filter(fn (Outcome $o): bool => $o->outcome === BookingOutcome::ATTENDED
                && $o->booking->arrived_at !== null
                && $o->booking->start_at !== null)
            ->map(fn (Outcome $o): float => Carbon::parse($o->booking->start_at->format('Y-m-d H:i:s'), $timezone)
                ->diffInMinutes(Carbon::parse($o->booking->arrived_at->format('Y-m-d H:i:s'), $timezone), false));

        return $delays->isEmpty() ? null : (int) round($delays->avg());
    }
}
