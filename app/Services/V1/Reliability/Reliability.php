<?php

namespace App\Services\V1\Reliability;

use App\Enums\PatientClass;

/** A patient's record, read for the clinic. See PatientClassifier. */
final class Reliability
{
    public function __construct(
        public readonly PatientClass $class,
        /** Over the counted bookings the class is read from (the last 10). */
        public readonly int $attended,
        public readonly int $noShows,
        public readonly int $lateCancels,
        /** Over the same stretch of time; they do not change the class. */
        public readonly int $earlyCancels,
        /** Attended ÷ counted, 0–100; null with nothing counted. */
        public readonly ?int $rate,
        /** Average minutes she arrives after her time (negative: early); null when unknown. */
        public readonly ?int $averageDelay,
    ) {}

    public function counted(): int
    {
        return $this->attended + $this->noShows + $this->lateCancels;
    }

    public function hasFailures(): bool
    {
        return $this->noShows + $this->lateCancels > 0;
    }

    /** Arrives late enough, on average, to be worth a reminder. */
    public function comesLate(): bool
    {
        return $this->averageDelay !== null
            && $this->averageDelay >= (int) config('clinic.self_booking.reliability.late_arrival_minutes');
    }

    /** One line for the clinic: «حضور 1 من 2 · عدم حضور 1». */
    public function summary(): string
    {
        if ($this->class === PatientClass::NEW && $this->earlyCancels === 0) {
            return __('reliability.summary.nothing');
        }

        $parts = [__('reliability.summary.attended', ['count' => $this->attended, 'of' => $this->counted()])];

        foreach (['no_shows' => $this->noShows, 'late_cancels' => $this->lateCancels, 'early_cancels' => $this->earlyCancels] as $key => $count) {
            if ($count > 0) {
                $parts[] = __('reliability.summary.'.$key, ['count' => $count]);
            }
        }

        return implode(' · ', $parts);
    }
}
