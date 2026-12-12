<?php

namespace App\Services\V1\Clinic;

use App\Enums\ClinicDayAction;
use App\Enums\ClinicDayChangeSource;
use App\Models\Clinic;
use App\Models\ClinicDayChange;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Writes the clinic-day change log. Called by whatever made the change —
 * HolidayService, OnlineClosedDayService, ClinicDayService — only once the
 * change has really happened, so repeating a click writes nothing.
 */
class ClinicDayLog
{
    /**
     * @param  array<string, mixed>  $details
     */
    public function record(
        Clinic $clinic,
        string $date,
        ClinicDayAction $action,
        ?User $by = null,
        ?ClinicDayChangeSource $source = null,
        array $details = [],
    ): ClinicDayChange {
        $by ??= auth()->user() instanceof User ? auth()->user() : null;

        return $clinic->dayChanges()->create([
            'date' => Carbon::parse($date)->toDateString(),
            'action' => $action,
            'source' => $source ?? ClinicDayChangeSource::current(),
            'details' => $details === [] ? null : $details,
            'changed_by' => $by?->id,
        ]);
    }
}
