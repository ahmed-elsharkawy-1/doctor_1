<?php

namespace App\Services\V1\Messaging;

use App\Models\Clinic;
use App\Models\Patient;
use Illuminate\Support\Carbon;

/**
 * Whether a booking taken right now will still get the visit-day reminder
 * (`clinic:send-daily-reminders`), with its Confirm/Cancel buttons.
 *
 * The same rules SendDailyRemindersCommand::due() applies when it sweeps, read
 * forward from the moment of booking: the reminder goes out at
 * Clinic::dailyReminderAt() on the visit day, in the clinic's timezone, and
 * only to a booking made at least the clinic's minimum hours before that,
 * starting after it and outside the WhatsApp cancel cutoff, at a clinic
 * sending it, to a patient who has not opted out of WhatsApp. Change one and
 * change the other.
 */
class DailyReminderSchedule
{
    /**
     * @param  string  $visitDate  the clinic day the booking is on, Y-m-d
     * @param  Carbon  $startAt  when the visit starts, on the clinic's clock
     * @param  Patient|null  $patient  null for a patient the clinic does not know yet
     */
    public function willRemind(Clinic $clinic, string $visitDate, Carbon $startAt, ?Patient $patient = null): bool
    {
        if (! $clinic->sendsDailyReminder()) {
            return false;
        }

        if ($patient?->whatsapp_opted_out_at !== null) {
            return false;
        }

        $now = Carbon::now($clinic->timezone);
        $reminderAt = $clinic->dailyReminderAt(Carbon::parse($visitDate, $clinic->timezone));

        // Already gone out today — or going out this very minute, which the
        // job reads as due.
        if ($now->gte($reminderAt)) {
            return false;
        }

        // Booked too close to the reminder: the job leaves it out, since the
        // booking confirmation has only just been sent.
        if ($now->gt($reminderAt->copy()->subHours($clinic->dailyReminderMinHours()))) {
            return false;
        }

        $startAt = $startAt->copy()->setTimezone($clinic->timezone);

        // A visit before the reminder, or inside the cancel cutoff when it
        // goes out, is never reminded. The cutoff is never negative, so this
        // covers both.
        return $startAt->gt($reminderAt->copy()->addMinutes($clinic->whatsAppCancelCutoffMinutes()));
    }
}
