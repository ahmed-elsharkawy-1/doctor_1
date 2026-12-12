<?php

namespace App\Services\V1\Booking;

use App\Enums\ApiErrorCode;
use App\Enums\BookingSource;
use App\Enums\ClinicDayAction;
use App\Enums\ClinicDayChangeSource;
use App\Exceptions\ApiException;
use App\Models\Branch;
use App\Models\Clinic;
use App\Models\ClinicOnlineClosedDay;
use App\Models\SlotHold;
use App\Models\User;
use App\Services\V1\Clinic\ClinicDayLog;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Closing one day to bookings from the public page, at one branch or at
 * every branch of the clinic.
 *
 * The secretary's switch for a day she wants to fill by phone only. Nothing
 * else changes: the day stays open in the schedule, the secretary books it,
 * and bookings already made on it are kept. Opening it again puts it straight
 * back on the page.
 */
class OnlineClosedDayService
{
    public function __construct(
        private readonly ClinicDayLock $lock,
        private readonly ClinicDayLog $log,
    ) {}

    /**
     * Closes the date at one branch, or at every branch when none is given.
     *
     * Under the clinic-day lock that website holds and bookings re-check this
     * inside, so a patient part-way through cannot slip a booking or a hold
     * in alongside the close.
     */
    public function close(Clinic $clinic, string $date, ?User $by = null, ?ClinicDayChangeSource $source = null, ?Branch $branch = null): void
    {
        $day = $this->assertNotPast($clinic, $date);
        $branches = $this->branches($clinic, $branch);

        $this->lock->claim($clinic, Carbon::parse($day, $clinic->timezone)->startOfDay(), function () use ($clinic, $day, $by, $source, $branches): void {
            foreach ($branches as $closing) {
                // Matched with whereDate: a date column reads back with a time
                // on some drivers, so an exact match would miss it.
                if ($this->rows($clinic, $day, $closing)->exists()) {
                    continue;
                }

                try {
                    $clinic->onlineClosedDays()->create(['branch_id' => $closing->id, 'date' => $day, 'closed_by' => $by?->id]);
                    $this->log->record($clinic, $day, ClinicDayAction::ONLINE_CLOSED, $by, $source, branchId: $closing->id);
                } catch (UniqueConstraintViolationException) {
                    // The app retrying: closed by the other request.
                }
            }

            // After the rows: a patient part-way through booking this day can
            // no longer finish, so their claim on a time stops greying it out
            // for the secretary.
            SlotHold::query()
                ->where('clinic_id', $clinic->id)
                ->whereIn('branch_id', $branches->pluck('id'))
                ->where('source', BookingSource::PATIENT_WEB)
                ->whereDate('visit_date', $day)
                ->delete();
        });
    }

    /** Opens the date at one branch, or at every branch when none is given. */
    public function open(Clinic $clinic, string $date, ?User $by = null, ?ClinicDayChangeSource $source = null, ?Branch $branch = null): void
    {
        $day = $this->day($clinic, $date);

        foreach ($this->branches($clinic, $branch) as $opening) {
            // Logged only when a row went: opening an open day changes nothing.
            if ($this->rows($clinic, $day, $opening)->delete() > 0) {
                $this->log->record($clinic, $day, ClinicDayAction::ONLINE_OPENED, $by, $source, branchId: $opening->id);
            }
        }
    }

    /** At the branch; the clinic's first one when none is given. */
    public function isClosed(Clinic $clinic, string $date, ?Branch $branch = null): bool
    {
        $branch ??= $clinic->firstBranch();

        return $branch !== null && $this->rows($clinic, $this->day($clinic, $date), $branch)->exists();
    }

    /**
     * The branch's closed dates between two days, keyed by date for a cheap
     * lookup; the clinic's first branch when none is given.
     *
     * @return Collection<string, int>
     */
    public function closedBetween(Clinic $clinic, string $from, string $to, ?Branch $branch = null): Collection
    {
        $branch ??= $clinic->firstBranch();

        if ($branch === null) {
            return collect();
        }

        return $clinic->onlineClosedDays()
            ->where('branch_id', $branch->id)
            ->whereDate('date', '>=', $this->day($clinic, $from))
            ->whereDate('date', '<=', $this->day($clinic, $to))
            ->pluck('date')
            ->map(static fn ($date) => Carbon::parse($date)->toDateString())
            ->flip();
    }

    /** What a crafted request for a closed day gets; the page never offers one. */
    public function assertOpen(Clinic $clinic, string $date, ?Branch $branch = null): void
    {
        if ($this->isClosed($clinic, $date, $branch)) {
            throw ApiException::make(
                ApiErrorCode::CLINIC_CLOSED_THAT_DAY,
                __('booking.self_booking.online_closed_day'),
                details: ['reason' => 'online_closed'],
                http: 409,
            );
        }
    }

    /**
     * The one branch asked for, never another clinic's; every branch when
     * none is.
     *
     * @return Collection<int, Branch>
     */
    private function branches(Clinic $clinic, ?Branch $branch): Collection
    {
        if ($branch !== null && $branch->clinic_id === $clinic->id) {
            return collect([$branch]);
        }

        return $clinic->branches()->reorder()->orderBy('id')->get();
    }

    /** @return HasMany<ClinicOnlineClosedDay, Clinic> */
    private function rows(Clinic $clinic, string $day, Branch $branch): HasMany
    {
        return $clinic->onlineClosedDays()->where('branch_id', $branch->id)->whereDate('date', $day);
    }

    private function day(Clinic $clinic, string $date): string
    {
        return Carbon::parse($date, $clinic->timezone)->toDateString();
    }

    /** A day already over has nothing left to close. */
    private function assertNotPast(Clinic $clinic, string $date): string
    {
        $day = $this->day($clinic, $date);

        if ($day < $clinic->currentDay()->toDateString()) {
            throw ApiException::make(
                ApiErrorCode::SLOT_OUTSIDE_WINDOW,
                __('booking.online_closed.past_day'),
                details: ['date' => $date],
                http: 409,
            );
        }

        return $day;
    }
}
