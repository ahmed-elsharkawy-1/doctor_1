<?php

namespace App\Services\V1\Reliability;

use App\Enums\BookingStatus;
use App\Enums\PatientClass;
use App\Models\Booking;
use App\Models\Branch;
use App\Models\Clinic;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The secretary's calls for one day: every booking still to come, sorted by
 * how likely the patient is not to turn up, each with what to do about it.
 * What she has been getting by hand (the Tuesday 8 Dec report), from the
 * same rules the public page applies.
 *
 *   high       Not committed, or banned — call, and warn what a no-show or a
 *              late cancel costs. Worst first.
 *   watch      Committed, but missed or cancelled late before — call.
 *   new        Nothing on record — confirmation call.
 *   committed  The rest — nothing, or a reminder to come on time.
 */
final class CallList
{
    public const SECTIONS = ['high', 'watch', 'new', 'committed'];

    public function __construct(
        private readonly PatientClassifier $classifier,
    ) {}

    /**
     * @return array<string, Collection<int, CallListRow>> every section, in order, possibly empty
     */
    public function for(Clinic $clinic, Branch $branch, Carbon $date): array
    {
        $bookings = $clinic->bookings()
            ->where('branch_id', $branch->id)
            ->whereIn('status', BookingStatus::occupyingSlot())
            ->onDate($date)
            ->whereNotNull('patient_id')
            ->with(['patient', 'visitType', 'reminders'])
            ->orderBy('start_at')
            ->get();

        $records = $this->classifier->forPatients($clinic, $bookings->pluck('patient_id'));

        $rows = $bookings->map(fn (Booking $booking): CallListRow => $this->row($booking, $records[$booking->patient_id]));

        $sections = array_fill_keys(self::SECTIONS, collect());

        foreach ($rows->groupBy('section') as $section => $inSection) {
            $sections[$section] = $inSection->values();
        }

        $sections['high'] = $sections['high']
            ->sortBy(fn (CallListRow $row): array => [
                $row->reliability->rate ?? 0,
                -$row->reliability->noShows,
                -$row->reliability->lateCancels,
            ])
            ->values();

        return $sections;
    }

    private function row(Booking $booking, Reliability $record): CallListRow
    {
        $blocked = $booking->patient->online_booking_blocked_at !== null;

        $section = match (true) {
            $blocked, $record->class === PatientClass::NOT_COMMITTED => 'high',
            $record->class === PatientClass::NEW => 'new',
            $record->hasFailures() => 'watch',
            default => 'committed',
        };

        $notes = [];

        if ($section === 'new' && $booking->visitType !== null && ! $booking->visitType->is_new_patient_type) {
            $notes[] = 'check_visit_type';
        }

        $messageFailed = $booking->reminderStatus() === 'failed' || $booking->dailyReminderStatus() === 'failed';

        if ($messageFailed) {
            $notes[] = 'message_failed';
        }

        if ($blocked) {
            $notes[] = 'blocked';
        }

        $action = match ($section) {
            'high', 'watch' => match (true) {
                $record->noShows > 0 => 'call_warn_no_show',
                $record->lateCancels > 0 => 'call_warn_late_cancel',
                default => 'call',
            },
            'new' => 'confirm_call',
            default => match (true) {
                $messageFailed => 'call',
                $record->comesLate() => 'remind_on_time',
                default => null,
            },
        };

        return new CallListRow($booking, $record, $section, $action, $notes);
    }
}
