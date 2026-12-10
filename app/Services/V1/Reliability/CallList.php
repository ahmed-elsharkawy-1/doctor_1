<?php

namespace App\Services\V1\Reliability;

use App\Enums\BookingStatus;
use App\Enums\PatientClass;
use App\Models\Booking;
use App\Models\Branch;
use App\Models\Clinic;
use App\Models\Patient;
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
        $riskyPhone = $this->onRiskyPhone($clinic, $bookings->pluck('patient')->unique('id')
            ->filter(fn (Patient $patient): bool => $records[$patient->id]->class === PatientClass::NEW));

        $partners = SharedSlots::partners($bookings);

        $rows = $bookings->map(fn (Booking $booking): CallListRow => $this->row(
            $booking,
            $records[$booking->patient_id],
            isset($matches[$booking->patient_id]),
            isset($blocked[$booking->patient_id]),
            isset($riskyPhone[$booking->patient_id]),
            isset($partners[$booking->id]),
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
     * Stretches of the day where the doctor may wait with nobody to see: two
     * or more bookings in a row, by time, all on the high-risk list. The
     * Tuesday report closes with these, so the secretary knows where a call,
     * the waiting list or a shared slot matters most.
     *
     * @param  array<string, Collection<int, CallListRow>>  $sections  from for()
     * @return list<array{from: Carbon, to: Carbon, rows: list<CallListRow>}>
     */
    public function riskyWindows(array $sections): array
    {
        $min = (int) config('clinic.self_booking.reliability.risky_window_min_bookings');
        $rows = collect($sections)->flatten(1)
            ->sortBy(fn (CallListRow $row): string => $row->booking->start_at?->format('Y-m-d H:i:s').'|'.str_pad((string) $row->booking->id, 12, '0', STR_PAD_LEFT))
            ->values();

        $windows = [];
        $run = [];

        foreach ([...$rows, null] as $row) {
            if ($row !== null && $row->section === 'high') {
                $run[] = $row;

                continue;
            }

            if (count($run) >= $min) {
                $windows[] = [
                    'from' => $run[0]->booking->start_at,
                    'to' => collect($run)->max(fn (CallListRow $each) => $each->booking->end_at),
                    'rows' => $run,
                ];
            }

            $run = [];
        }

        return $windows;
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

    /**
     * New names on a number whose other patient is banned or not committed:
     * the way round a ban is to book under a child's name. Not refused (it is
     * usually a real child), but called.
     *
     * @param  Collection<int, Patient>  $newPatients
     * @return array<int, true>
     */
    private function onRiskyPhone(Clinic $clinic, Collection $newPatients): array
    {
        if ($newPatients->isEmpty()) {
            return [];
        }

        $others = $clinic->patients()
            ->whereIn('phone', $newPatients->pluck('phone')->unique()->values())
            ->get(['id', 'phone', 'online_booking_blocked_at']);

        $records = $this->classifier->forPatients($clinic, $others->pluck('id'));

        $risky = $others->filter(fn (Patient $other): bool => $other->online_booking_blocked_at !== null
            || $records[$other->id]->class === PatientClass::NOT_COMMITTED);

        return $newPatients
            ->filter(fn (Patient $patient): bool => $risky->contains(
                fn (Patient $other): bool => $other->phone === $patient->phone && $other->id !== $patient->id,
            ))
            ->mapWithKeys(fn (Patient $patient): array => [$patient->id => true])
            ->all();
    }

    private function row(Booking $booking, Reliability $record, bool $possibleMatch, bool $blocked, bool $riskyPhone, bool $sharedSlot): CallListRow
    {
        $section = match (true) {
            $blocked, $riskyPhone, $record->class === PatientClass::NOT_COMMITTED => 'high',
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

        if ($riskyPhone) {
            $notes[] = 'shared_phone_risky';
        }

        // Two bookings on one slot (smart overbooking): a "no" from the
        // risky one leaves the slot to the other.
        if ($sharedSlot) {
            $notes[] = 'shared_slot';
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
