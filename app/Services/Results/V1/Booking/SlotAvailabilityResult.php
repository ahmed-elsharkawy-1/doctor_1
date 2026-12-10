<?php

namespace App\Services\Results\V1\Booking;

use App\Services\Results\ServiceResult;
use App\Services\V1\Booking\DayAvailability;
use App\Services\V1\Booking\Slot;
use App\Support\Wire;

final class SlotAvailabilityResult extends ServiceResult
{
    public function __construct(private readonly DayAvailability $availability) {}

    public function toArray(): array
    {
        $availability = $this->availability;

        return [
            'date' => Wire::date($availability->date),
            'is_open' => $availability->isOpen,
            'closed_reason' => $availability->closedReason === null ? null : Wire::enum(
                $availability->closedReason,
                $availability->closedReason->label(),
            ),
            'visit_type' => [
                'id' => $availability->visitType->id,
                'name' => $availability->visitType->name,
                // This date's length, which a clinic may have set apart
                // from the visit type's usual one — the slots follow it.
                'duration_minutes' => $availability->visitType->clinic->visitMinutesOn(
                    $availability->date,
                    $availability->visitType,
                ),
            ],
            'available_count' => $availability->availableCount(),
            // The full list, taken slots included — the UI greys and strikes
            // them through rather than hiding them (SPEC §5.1).
            'slots' => array_map(
                static fn (Slot $slot): array => [
                    'start_time' => Wire::time($slot->startAt),
                    'end_time' => Wire::time($slot->endAt),
                    'is_available' => $slot->isAvailable,
                    // Free because a likely no-show holds it (smart
                    // overbooking): mark it «مشترك» for the secretary.
                    'shared' => $slot->isShared(),
                    // 01:00 in an evening that runs past midnight: still
                    // this `date`, but the app must not show it as morning.
                    'after_midnight' => ! $slot->startAt->isSameDay($availability->date),
                ],
                $availability->slots,
            ),
        ];
    }
}
