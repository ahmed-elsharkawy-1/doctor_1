<?php

namespace App\Enums;

/**
 * Which popup the public booking page shows before it books.
 *
 * `reminder_ahead` (Version A): the visit-day WhatsApp reminder is still to
 * come for this booking, and the patient confirms or cancels from it.
 *
 * `confirms_now` (Version B): no reminder will reach this booking — it has
 * already gone out today, or this booking would not get one at all.
 *
 * Only the popup's wording: either way the booking written is the same.
 * Decided on the server, and asked again when the patient taps confirm.
 */
enum BookingConfirmVersion: string
{
    case REMINDER_AHEAD = 'reminder_ahead';
    case CONFIRMS_NOW = 'confirms_now';
}
