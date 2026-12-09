<?php

namespace App\Enums;

/**
 * What a finished booking says about the patient's reliability. Read from
 * the booking (status, cancel reason, timing), never stored. See
 * App\Services\V1\Reliability\BookingOutcomes.
 *
 * A booking that says nothing about her (the clinic cancelled it, a
 * rebooking, a visit she left half-way) has no outcome at all: null.
 */
enum BookingOutcome: string
{
    case ATTENDED = 'attended';

    /** Cancelled by the patient far enough ahead: the slot is usually refilled. */
    case EARLY_CANCEL = 'early_cancel';

    /** Cancelled by the patient close to the visit: the slot is often lost. */
    case LATE_CANCEL = 'late_cancel';

    case NO_SHOW = 'no_show';

    /** Points towards the ban. */
    public function points(): int
    {
        return match ($this) {
            self::NO_SHOW => (int) config('clinic.self_booking.reliability.points.no_show'),
            self::LATE_CANCEL => (int) config('clinic.self_booking.reliability.points.late_cancel'),
            default => 0,
        };
    }

    /** Whether it counts against her reliability (early cancels do not). */
    public function isFailure(): bool
    {
        return $this === self::NO_SHOW || $this === self::LATE_CANCEL;
    }
}
