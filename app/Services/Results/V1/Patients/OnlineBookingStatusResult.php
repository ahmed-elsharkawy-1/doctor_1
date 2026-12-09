<?php

namespace App\Services\Results\V1\Patients;

use App\Enums\BookingOutcome;
use App\Models\Patient;
use App\Services\Results\ServiceResult;
use App\Services\V1\Patients\OnlineBookingService;
use App\Services\V1\Reliability\PatientClassifier;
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
        $reason = $this->patient->online_booking_block_reason;
        $pausedUntil = $this->onlineBooking->pausedUntil($this->patient);
        $record = app(PatientClassifier::class)->for($this->patient);

        return [
            'allowed' => ! $this->onlineBooking->isBlocked($this->patient),
            'blocked_at' => $this->patient->online_booking_blocked_at === null
                ? null
                : Wire::dateTime($this->patient->online_booking_blocked_at),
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
            // Her class, from her last counted bookings, whatever the switch.
            'reliability' => [
                'class' => Wire::enum($record->class, $record->class->label()),
                'summary' => $record->summary(),
                'attended' => $record->attended,
                'no_shows' => $record->noShows,
                'late_cancels' => $record->lateCancels,
                'early_cancels' => $record->earlyCancels,
                'rate' => $record->rate,
                'average_delay_minutes' => $record->averageDelay,
            ],
        ];
    }
}
