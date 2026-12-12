<?php

namespace App\Services\V1\Clinic;

use App\DTOs\V1\Settings\SchedulePeriodData;
use App\Enums\ApiErrorCode;
use App\Enums\BookingStatus;
use App\Enums\ClinicDayAction;
use App\Enums\ClinicDayChangeSource;
use App\Enums\DayOfWeek;
use App\Exceptions\ApiException;
use App\Models\Branch;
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
 * One date of one branch, as the super admin's «أيام العيادة» page sees it:
 * whether the branch works, whether patients can book the clinic on the
 * website at it, and the switches that change both.
 *
 * Closing a working day makes it a holiday for that branch; closing an extra
 * day removes it. Opening removes the holidays that close the branch that
 * date — one for every branch stays for the others — and a day the branch is
 * normally off gets an extra day with the hours given. Bookings on the date
 * are never touched.
 * Every change goes to ClinicDayLog.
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
     *     branch: Branch,
     *     is_past: bool,
     *     holiday: ClinicHoliday|null,
     *     holiday_for_all: bool,
     *     extra_day: ClinicExtraDay|null,
     *     weekly_open: bool,
     *     works: bool,
     *     hours: string|null,
     *     online_closed: bool,
     *     bookings_count: int,
     * }
     */
    public function state(Clinic $clinic, string $date, ?Branch $branch = null): array
    {
        $branch = $this->branch($clinic, $branch);
        $day = $this->day($date);
        $holidays = ClinicHoliday::query()->closing($branch)->whereDate('date', $day)->get();
        $extra = $branch->extraDays()->whereDate('date', $day)->first();
        $weeklyOpen = (bool) $branch->scheduleFor(DayOfWeek::fromDate(Carbon::parse($day)))?->is_open;
        $schedule = $branch->scheduleOn($day);

        return [
            'date' => $day,
            'day' => DayOfWeek::fromDate(Carbon::parse($day)),
            'branch' => $branch,
            'is_past' => $day < $clinic->currentDay()->toDateString(),
            'holiday' => $holidays->first(),
            'holiday_for_all' => $holidays->contains(fn (ClinicHoliday $holiday): bool => $holiday->branch_id === null)
                && $clinic->branches()->count() > 1,
            'extra_day' => $extra,
            'weekly_open' => $weeklyOpen,
            'works' => $holidays->isEmpty() && ($extra !== null || $weeklyOpen),
            'hours' => $schedule?->is_open
                ? $schedule->periods->map(static fn (ClinicSchedulePeriod $period): string => $period->readableRange())->implode('، ')
                : null,
            'online_closed' => $this->onlineClosedDays->isClosed($clinic, $day, $branch),
            'bookings_count' => $this->bookingsCount($branch, $day),
        ];
    }

    /**
     * The branch does not work on the date. Its bookings stay; cancelling
     * them is the clinic's own bulk cancellation.
     */
    public function close(Clinic $clinic, string $date, ?User $by = null, ?string $note = null, ?Branch $branch = null): void
    {
        $state = $this->state($clinic, $date, $branch);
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
                ]), $state['branch']->id);
            }

            // Still a working weekday without the extra day: a holiday closes it.
            if ($state['weekly_open']) {
                $this->holidays->create(
                    $clinic,
                    $state['date'],
                    $note,
                    force: true,
                    branchIds: [$state['branch']->id],
                    actor: $by,
                    source: ClinicDayChangeSource::ADMIN,
                );
            }
        });
    }

    /**
     * The branch works on the date. Holidays closing it are removed — one
     * for every branch is kept for the others — and a day it is normally off
     * needs `$periods`, the hours it opens.
     *
     * @param  list<array{start_time: string, end_time: string}>  $periods
     */
    public function open(Clinic $clinic, string $date, ?User $by = null, array $periods = [], ?Branch $branch = null): void
    {
        $state = $this->state($clinic, $date, $branch);
        $this->assertNotPast($state);

        if ($state['works']) {
            throw $this->noChange(__('clinic_days.errors.already_open'));
        }

        $needsHours = ! $state['weekly_open'] && $state['extra_day'] === null;
        $hours = $needsHours ? $this->validHours($state['branch'], $state['date'], $periods) : [];

        DB::transaction(function () use ($clinic, $state, $by, $needsHours, $hours): void {
            $this->liftHolidays($clinic, $state['branch'], $state['date'], $by);

            if ($needsHours) {
                $state['branch']->extraDays()->create([
                    'clinic_id' => $clinic->id,
                    'date' => $state['date'],
                    'periods' => $hours,
                    'created_by' => $by?->id,
                ]);

                $this->log->record($clinic, $state['date'], ClinicDayAction::EXTRA_DAY_ADDED, $by, ClinicDayChangeSource::ADMIN, [
                    'periods' => $hours,
                ], $state['branch']->id);
            }
        });
    }

    public function closeOnline(Clinic $clinic, string $date, ?User $by = null, ?Branch $branch = null): void
    {
        $state = $this->state($clinic, $date, $branch);
        $this->assertNotPast($state);

        if ($state['online_closed']) {
            throw $this->noChange(__('clinic_days.errors.online_already_closed'));
        }

        $this->onlineClosedDays->close($clinic, $state['date'], $by, ClinicDayChangeSource::ADMIN, $state['branch']);
    }

    public function openOnline(Clinic $clinic, string $date, ?User $by = null, ?Branch $branch = null): void
    {
        $state = $this->state($clinic, $date, $branch);
        $this->assertNotPast($state);

        if (! $state['online_closed']) {
            throw $this->noChange(__('clinic_days.errors.online_already_open'));
        }

        $this->onlineClosedDays->open($clinic, $state['date'], $by, ClinicDayChangeSource::ADMIN, $state['branch']);
    }

    /**
     * Removes the date's holidays that close this branch, and only for it:
     * one for every branch becomes one for each of the others, as the clinic's
     * own holiday screen stores a holiday for some branches.
     */
    private function liftHolidays(Clinic $clinic, Branch $branch, string $date, ?User $by): void
    {
        $rows = ClinicHoliday::query()->closing($branch)->whereDate('date', $date)->get();

        if ($rows->isEmpty()) {
            return;
        }

        foreach ($rows as $row) {
            $row->delete();

            if ($row->branch_id !== null) {
                continue;
            }

            foreach ($clinic->branches()->whereKeyNot($branch->id)->pluck('id') as $otherId) {
                $clinic->holidays()->create([
                    'branch_id' => $otherId,
                    'group_id' => $row->group_id,
                    'date' => $date,
                    'note' => $row->note,
                ]);
            }
        }

        $this->log->record($clinic, $date, ClinicDayAction::HOLIDAY_REMOVED, $by, ClinicDayChangeSource::ADMIN, branchId: $branch->id);
    }

    /**
     * Checked as the weekly schedule checks a day, with one rule more: none
     * past midnight. Nor before the night before's overnight period closes —
     * those hours belong to the evening that ran into them.
     *
     * @param  list<array{start_time: string, end_time: string}>  $periods
     * @return list<array{start_time: string, end_time: string}>
     */
    private function validHours(Branch $branch, string $date, array $periods): array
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

        $overnight = $branch->scheduleOn(Carbon::parse($date)->subDay())?->overnightPeriod();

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

    /** The clinic's first branch when none is given; never another clinic's. */
    private function branch(Clinic $clinic, ?Branch $branch): Branch
    {
        if ($branch !== null && $branch->clinic_id === $clinic->id) {
            return $branch;
        }

        return $clinic->firstBranch() ?? throw ApiException::make(ApiErrorCode::RESOURCE_NOT_FOUND, __('clinic_days.errors.no_branch'), http: 404);
    }

    private function bookingsCount(Branch $branch, string $day): int
    {
        return $branch->clinic->bookings()
            ->where('branch_id', $branch->id)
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
