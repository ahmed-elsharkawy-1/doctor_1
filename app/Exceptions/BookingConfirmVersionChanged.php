<?php

namespace App\Exceptions;

use App\Enums\BookingConfirmVersion;
use RuntimeException;

/**
 * The popup the patient tapped is no longer the one that applies — opened
 * at 7:59, confirmed at 8:01 — so nothing was booked. The page shows the
 * popup for `$current` and lets them tap again.
 */
class BookingConfirmVersionChanged extends RuntimeException
{
    public function __construct(public readonly BookingConfirmVersion $current)
    {
        parent::__construct('The booking confirmation popup changed version.');
    }
}
