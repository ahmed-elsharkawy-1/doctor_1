<?php

namespace App\Services\V1\Reliability;

use App\Enums\BookingOutcome;
use App\Models\Booking;
use Illuminate\Support\Carbon;

/** One counted booking. See BookingOutcomes. */
final class Outcome
{
    public function __construct(
        public readonly Booking $booking,
        public readonly BookingOutcome $outcome,
        /** When it happened: the visit's time, or the moment of a cancel. Clinic time. */
        public readonly Carbon $at,
        /** When it was recorded. Clinic time. */
        public readonly Carbon $closedAt,
    ) {}
}
