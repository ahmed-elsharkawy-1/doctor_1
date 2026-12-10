<?php

namespace App\Services\Results\V1\Reliability;

use App\Models\Booking;
use App\Services\V1\Reliability\CallListRow;
use App\Support\PhoneNumber;
use App\Support\Wire;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The confirmation calls for a day, for the staff app: the same sections,
 * actions, notes and risky windows as the web calls screen.
 */
final class CallListResult
{
    /**
     * @param  array<string, Collection<int, CallListRow>>  $sections
     * @param  list<array{from: Carbon, to: Carbon, rows: list<CallListRow>}>  $windows
     */
    public function __construct(
        private readonly Carbon $date,
        private readonly array $sections,
        private readonly array $windows,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'date' => Wire::date($this->date),
            'total' => array_sum(array_map('count', $this->sections)),
            'sections' => collect($this->sections)->map(fn (Collection $rows, string $key): array => [
                'key' => $key,
                'title' => __('reliability.calls.section.'.$key),
                'rows' => $rows->map(fn (CallListRow $row): array => $this->row($row))->values()->all(),
            ])->values()->all(),
            'risky_windows' => array_map(fn (array $window): array => [
                'from' => Wire::time($window['from']),
                'to' => Wire::time($window['to']),
                'booking_ids' => array_map(fn (CallListRow $row): int => $row->booking->id, $window['rows']),
            ], $this->windows),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(CallListRow $row): array
    {
        /** @var Booking $booking */
        $booking = $row->booking;
        $record = $row->reliability;

        return [
            'booking_id' => $booking->id,
            'start_time' => $booking->start_at === null ? null : Wire::time($booking->start_at),
            'visit_type' => $booking->visitType === null ? null : ['id' => $booking->visitType->id, 'name' => $booking->visitType->name],
            'patient' => [
                'id' => $booking->patient->id,
                'code' => $booking->patient->code,
                'name' => $booking->patient->name,
                'phone' => Wire::phone(PhoneNumber::tryParse($booking->patient->phone)),
            ],
            'class' => Wire::enum($record->class, $record->class->label()),
            'summary' => $record->summary(),
            'action' => $row->action === null ? null : [
                'value' => $row->action,
                'display' => __('reliability.action.'.$row->action),
            ],
            'notes' => array_map(fn (string $note): array => [
                'value' => $note,
                'display' => __('reliability.note.'.$note),
            ], $row->notes),
            'shares_slot_with' => $booking->shares_slot_with,
        ];
    }
}
