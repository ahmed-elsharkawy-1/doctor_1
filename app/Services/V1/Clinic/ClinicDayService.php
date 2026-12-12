<?php

namespace App\Services\V1\Clinic;

use App\DTOs\V1\Settings\SchedulePeriodData;
use App\Enums\ApiErrorCode;
use App\Enums\BookingStatus;
use App\Enums\ClinicDayAction;
use App\Enums\ClinicDayChangeSource;
use App\Enums\DayOfWeek;
use App\Exceptions\ApiException;
use App\Models\Clinic;
use App\Models\ClinicExtraDay;
use App\Models\ClinicHoliday;
use App\Models\ClinicSchedulePeriod;
use App\Models\User;
use App\Services\V1\Booking\OnlineClosedDayService;
use App\Services\V1\Settings\HolidayService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One date of one clinic, as the super admin's «أيام العيادة» page sees it:
 * whether the clinic works, whether patients can book it on the website, and
 * the switches that change both.
 *
 * Closing a working day makes it a holiday; closing an extra day removes it.
 * Opening a holiday removes it; opening a day the clinic is normally off adds
 * an extra day with the hours given. Bookings on the date are never touched.
 * Every change goes to ClinicDayLog, through the service that made it.
 */
class ClinicDayService
{
    public function __construct(
        private readonly HolidayService $holidays,
        private readonly OnlineClosedDayService $onlineClosedDays,
        private readonly ClinicDayLog $log,
    ) {}

    /**
     * @return array{
     *     date: string,
     *     day: DayOfWeek,
     *     is_past: bool,
     *     holiday: ClinicHoliday|null,
     *     extra_day: ClinicExtraDay|null,
     *     weekly_open: bool,
     *     works: bool,
     *     hours: string|null,
     *     online_closed: bool,
     *     bookings_count: int,
     * }
     */
    public function state(Clinic $clinic, string $date): array
    {
        $day = $this->day($date);
        $holiday = $clinic->holidays()->whereDate('date', $day)->first();
        $extra = $clinic->extraDays()->whereDate('date', $day)->first();
        $weekly = $clinic->scheduleFor(DayOfWeek::fromDate(Carbon::parse($day)));
        $weeklyOpen = (bool) $weekly?->is_open;
        $schedule = $clinic->scheduleOn($day);

        return [
            'date' => $day,
            'day' => DayOfWeek::fromDate(Carbon::parse($day)),
            'is_past' => $day < $clinic->currentDay()->toDateString(),
            'holiday' => $holiday,
            'extra_day' => $extra,
            'weekly_open' => $weeklyOpen,
            'works' => $holiday === null && ($extra !== null || $weeklyOpen),
            'hours' => $schedule?->is_open
                ? $schedule->periods->map(static fn (ClinicSchedulePeriod $period): string => $period->readableRange())->implode('، ')
                : null,
            'online_closed' => $this->onlineClosedDays->isClosed($clinic, $day),
            'bookings_count' => $this->bookingsCount($clinic, $day),
        ];
    }

    /**
     * The clinic does not work on the date. Its bookings stay; cancelling
     * them is the clinic's own bulk cancellation.
     */
    public function close(Clinic $clinic, string $date, ?User $by = null, ?string $note = null): void
    {
        $state = $this->state($clinic, $date);
        $this->assertNotPast($state);

        if (! $state['works']) {
            throw $this->noChange(__('clinic_days.errors.already_closed'));
        }

        DB::transaction(function () use ($clinic, $state, $by, $note): void {
            if ($state['extra_day'] !== null) {
                $state['extra_day']->delete();
                $this->log->record($clinic, $state['date'], ClinicDayAction::EXTRA_DAY_REMOVED, $by, ClinicDayChangeSource::ADMIN, array_filter([
                    'note' => $note,
                    'bookings_count' => $state['bookings_count'] ?: null,
                ]));
            }

            // Still a working weekday without the extra day: a holiday closes it.
            if ($state['weekly_open']) {
                $this->holidays->create($clinic, $state['date'], $note, force: true, by: $by, source: ClinicDayChangeSource::ADMIN);
            }
        });
    }

    /**
     * The clinic works on the date. A holiday is removed; a day it is
     * normally off needs `$periods`, the hours it opens.
     *
     * @param  list<array{start_time: string, end_time: string}>  $periods
     */
    public function open(Clinic $clinic, string $date, ?User $by = null, array $periods = []): void
    {
        $state = $this->state($clinic, $date);
        $this->assertNotPast($state);

        if ($state['works']) {
            throw $this->noChange(__('clinic_days.errors.already_open'));
        }

        $needsHours = ! $state['weekly_open'] && $state['extra_day'] === null;
        $hours = $needsHours ? $this->validHours($clinic, $state['date'], $periods) : [];

        DB::transaction(function () use ($clinic, $state, $by, $needsHours, $hours): void {
            if ($state['holiday'] !== null) {
                $this->holidays->delete($clinic, $state['holiday']->id, by: $by, source: ClinicDayChangeSource::ADMIN);
            }

            if ($needsHours) {
                $clinic->extraDays()->create([
                    'date' => $state['date'],
                    'periods' => $hours,
                    'created_by' => $by?->id,
                ]);

                $this->log->record($clinic, $state['date'], ClinicDayAction::EXTRA_DAY_ADDED, $by, ClinicDayChangeSource::ADMIN, [
                    'periods' => $hours,
                ]);
            }
        });
    }

    public function closeOnline(Clinic $clinic, string $date, ?User $by = null): void
    {
        $state = $this->state($clinic, $date);
        $this->assertNotPast($state);

        if ($state['online_closed']) {
            throw $this->noChange(__('clinic_days.errors.online_already_closed'));
        }

        $this->onlineClosedDays->close($clinic, $state['date'], $by, ClinicDayChangeSource::ADMIN);
    }

    public function openOnline(Clinic $clinic, string $date, ?User $by = null): void
    {
        $state = $this->state($clinic, $date);
        $this->assertNotPast($state);

        if (! $state['online_closed']) {
            throw $this->noChange(__('clinic_days.errors.online_already_open'));
        }

        $this->onlineClosedDays->open($clinic, $state['date'], $by, ClinicDayChangeSource::ADMIN);
    }

    /**
     * Checked as the weekly schedule checks a day, with one rule more: none
     * past midnight. Nor before the night before's overnight period closes —
     * those hours belong to the evening that ran into them.
     *
     * @param  list<array{start_time: string, end_time: string}>  $periods
     * @return list<array{start_time: string, end_time: string}>
     */
    private function validHours(Clinic $clinic, string $date, array $periods): array
    {
        $periods = array_map(static fn (array $period): SchedulePeriodData => SchedulePeriodData::fromArray($period), array_values($periods));

        if ($periods === []) {
            throw ApiException::make(ApiErrorCode::SCHEDULE_PERIOD_INVALID, __('clinic_days.errors.hours_required'));
        }

        foreach ($periods as $period) {
            if ($period->crossesMidnight() || $period->startTime === $period->endTime) {
                throw ApiException::make(
                    ApiErrorCode::SCHEDULE_PERIOD_INVALID,
                    __('clinic_days.errors.period_invalid'),
                    details: $period->toAttributes(),
                );
            }
        }

        foreach ($periods as $i => $period) {
            foreach (array_slice($periods, $i + 1) as $other) {
                if ($period->overlaps($other)) {
                    throw ApiException::make(ApiErrorCode::SCHEDULE_PERIOD_OVERLAP, __('settings.schedule.period_overlap'));
                }
            }
        }

        $overnight = $clinic->scheduleOn(Carbon::parse($date)->subDay())?->overnightPeriod();

        if ($overnight !== null) {
            foreach ($periods as $period) {
                if ($period->startTime < $overnight->endTime()) {
                    throw ApiException::make(
                        ApiErrorCode::SCHEDULE_PERIOD_OVERLAP,
                        __('clinic_days.errors.overnight_clash', ['time' => $overnight->endTime()]),
                    );
                }
            }
        }

        usort($periods, static fn (SchedulePeriodData $a, SchedulePeriodData $b): int => $a->startTime <=> $b->startTime);

        return array_map(static fn (SchedulePeriodData $period): array => $period->toAttributes(), $periods);
    }

    private function bookingsCount(Clinic $clinic, string $day): int
    {
        return $clinic->bookings()
            ->whereDate('visit_date', $day)
            ->whereIn('status', BookingStatus::pending())
            ->count();
    }

    /** @param  array{is_past: bool}  $state */
    private function assertNotPast(array $state): void
    {
        if ($state['is_past']) {
            throw ApiException::make(ApiErrorCode::SLOT_OUTSIDE_WINDOW, __('clinic_days.errors.past_day'), http: 409);
        }
    }

    private function noChange(string $message): ApiException
    {
        return ApiException::make(ApiErrorCode::CLINIC_DAY_NO_CHANGE, $message, http: 409);
    }

    private function day(string $date): string
    {
        return Carbon::parse($date)->toDateString();
    }
}
