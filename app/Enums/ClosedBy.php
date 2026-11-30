<?php

namespace App\Enums;

/**
 * Who ended a booking — set once, by the path that moved it to done,
 * cancelled or no-show, and never changed after (those statuses are final).
 *
 * `clinic` is the clinic's own team: the secretary cancelling for a patient,
 * marking a no-show or a finished visit, or cancelling the day / postponing.
 * `whatsapp` is the patient tapping Cancel on a WhatsApp message.
 * `daily_job` is the end-of-day close (clinic:close-day) tidying a night the
 * secretary left unfinished.
 *
 * Null on a booking still open. On bookings closed before this was recorded
 * it was filled in afterwards (bookings:backfill-closed-by); where the old
 * data only suggests the answer, `closed_by_inferred` says so.
 */
enum ClosedBy: string
{
    case CLINIC = 'clinic';
    case WHATSAPP = 'whatsapp';
    case DAILY_JOB = 'daily_job';

    public function label(): string
    {
        return __('booking.closed_by.'.$this->value);
    }
}
