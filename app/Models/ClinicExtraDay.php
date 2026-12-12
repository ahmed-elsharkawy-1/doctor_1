<?php

namespace App\Models;

use App\Enums\DayOfWeek;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A date the clinic opens outside its weekly schedule, with its own hours.
 * Read through Clinic::scheduleOn(), which hands it out as a schedule.
 */
class ClinicExtraDay extends Model
{
    protected $fillable = [
        'clinic_id',
        'date',
        'periods',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'periods' => 'array',
        ];
    }

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /**
     * The day as an open weekly schedule, never saved: every reader of a
     * date's hours then treats it exactly as it treats a working weekday.
     */
    public function asSchedule(): ClinicSchedule
    {
        $schedule = new ClinicSchedule([
            'clinic_id' => $this->clinic_id,
            'day_of_week' => DayOfWeek::fromDate(Carbon::parse($this->date->toDateString())),
            'is_open' => true,
        ]);

        $periods = collect($this->periods)
            ->map(static fn (array $period): ClinicSchedulePeriod => new ClinicSchedulePeriod([
                'start_time' => $period['start_time'],
                'end_time' => $period['end_time'],
            ]))
            ->sortBy(static fn (ClinicSchedulePeriod $period): string => $period->startTime())
            ->values();

        return $schedule->setRelation('periods', $periods);
    }

    /** "5:00 مساءً – 10:00 مساءً، 11:00 …" */
    public function readableHours(): string
    {
        return $this->asSchedule()->periods
            ->map(static fn (ClinicSchedulePeriod $period): string => $period->readableRange())
            ->implode('، ');
    }
}
