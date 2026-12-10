<?php

namespace App\Services\Results\V1\Patients;

use App\Enums\BookingOutcome;
use App\Models\Patient;
use App\Services\Results\ServiceResult;
use App\Services\V1\Patients\OnlineBookingService;
use App\Services\V1\Reliability\PatientClassifier;
use App\Services\V1\Reliability\PatientLinks;
use App\Support\PhoneNumber;
use App\Support\Wire;

/**
 * Whether a patient may book on the public page, and how close the
 * reliability rules are to blocking them — on the patient's page, and back
 * from the switch.
 */
final class OnlineBookingStatusResult extends ServiceResult
{
    public function __construct(
        private readonly Patient $patient,
        private readonly OnlineBookingService $onlineBooking,
    ) {}

    public function toArray(): array
    {
        // Her own ban, or one on a file the clinic linked to hers.
        $blocked = $this->onlineBooking->blockedFile($this->patient);
        $reason = $blocked?->online_booking_block_reason;
        $pausedUntil = $this->onlineBooking->pausedUntil($this->patient);
        $record = app(PatientClassifier::class)->for($this->patient);
        $links = app(PatientLinks::class);

        return [
            'allowed' => $blocked === null,
            'blocked_at' => $blocked === null
                ? null
                : Wire::dateTime($blocked->online_booking_blocked_at),
            'reason' => $reason === null ? null : Wire::enum($reason, $reason->label()),
            // What the rules are counting now: inside the window, and after
            // the clinic last lifted a block.
            'points' => $this->onlineBooking->points($this->patient),
            'points_threshold' => $this->onlineBooking->banPoints(),
            // A short pause after a late cancel or a no-show; null when none.
            'paused_until' => $pausedUntil === null ? null : Wire::dateTime($pausedUntil),
            // Kept for older app builds: two no-shows alone reach the ban.
            'counted_no_shows' => $this->onlineBooking->countedNoShows($this->patient),
            'threshold' => (int) ceil($this->onlineBooking->banPoints() / max(1, BookingOutcome::NO_SHOW->points())),
            'window_days' => $this->onlineBooking->banWindowDays(),
            // Whether no-shows block automatically at this clinic. A block set
            // by hand applies either way.
            'rule_enabled' => (bool) $this->patient->clinic->no_show_block_enabled,
            // Whether this clinic shows patient classes (a platform switch).
            'classes_enabled' => $classesOn = (bool) $this->patient->clinic->reliability_classes_enabled,
            // Her record, from her last counted bookings, whatever the ban
            // switch; the class itself only where classes are on.
            'reliability' => [
                'class' => $classesOn ? Wire::enum($record->class, $record->class->label()) : null,
                'summary' => $record->summary(),
                'attended' => $record->attended,
                'no_shows' => $record->noShows,
                'late_cancels' => $record->lateCancels,
                'early_cancels' => $record->earlyCancels,
                'rate' => $record->rate,
                'average_delay_minutes' => $record->averageDelay,
                // Her other files the clinic linked: the record above reads them all.
                'linked_patients' => $this->files($links->linked($this->patient)),
                // Same full name, or same browser with a risky file, on another
                // number; not yet decided (web app only, for now).
                'possible_matches' => $this->matches($links),
            ],
        ];
    }

    /**
     * Each possible match with why it was raised: `name`, `device` or both.
     *
     * @return list<array<string, mixed>>
     */
    private function matches(PatientLinks $links): array
    {
        $byDevice = collect($links->deviceMatchesFor($this->patient->clinic, collect([$this->patient]))[$this->patient->id] ?? [])
            ->pluck('id')
            ->all();

        return collect($links->possibleMatches($this->patient))->map(function (Patient $file) use ($byDevice): array {
            $sameName = $file->name_key !== null && $file->name_key === $this->patient->name_key;
            $sameDevice = in_array($file->id, $byDevice, true);

            return [
                ...$this->files([$file])[0],
                'reasons' => array_values(array_filter([$sameName ? 'name' : null, $sameDevice ? 'device' : null])),
            ];
        })->values()->all();
    }

    /**
     * @param  iterable<Patient>  $files
     * @return list<array<string, mixed>>
     */
    private function files(iterable $files): array
    {
        return collect($files)->map(fn (Patient $file): array => [
            'id' => $file->id,
            'name' => $file->name,
            'code' => $file->code,
            'phone' => Wire::phone(PhoneNumber::tryParse($file->phone)),
        ])->values()->all();
    }
}
