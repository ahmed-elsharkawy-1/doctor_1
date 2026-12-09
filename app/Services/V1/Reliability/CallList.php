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
        private readonly PatientLinks $links,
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
        $matches = $this->links->possibleMatchesFor($clinic, $bookings->pluck('patient')->unique('id'));
        $blocked = $this->blockedPatients($clinic, $bookings->pluck('patient_id'));

        $rows = $bookings->map(fn (Booking $booking): CallListRow => $this->row(
            $booking,
            $records[$booking->patient_id],
            isset($matches[$booking->patient_id]),
            isset($blocked[$booking->patient_id]),
        ));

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

    /**
     * Who is banned from online booking, on her own file or a linked one.
     *
     * @param  Collection<int, int>  $patientIds
     * @return array<int, true>
     */
    private function blockedPatients(Clinic $clinic, Collection $patientIds): array
    {
        $groups = $this->links->groupsFor($clinic->id, $patientIds);

        $banned = array_flip($clinic->patients()
            ->whereIn('id', collect($groups)->flatten()->unique()->values())
            ->whereNotNull('online_booking_blocked_at')
            ->pluck('id')
            ->all());

        return collect($groups)
            ->filter(fn (array $group): bool => array_intersect_key(array_flip($group), $banned) !== [])
            ->map(fn (): bool => true)
            ->all();
    }

    private function row(Booking $booking, Reliability $record, bool $possibleMatch, bool $blocked): CallListRow
    {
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

        // The same full name on another number: the patient page asks.
        if ($possibleMatch) {
            $notes[] = 'possible_match';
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
