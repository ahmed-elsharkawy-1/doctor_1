<?php

namespace App\Services\V1\Booking;

use App\Enums\ApiErrorCode;
use App\Enums\BookingSource;
use App\Enums\ClinicDayAction;
use App\Enums\ClinicDayChangeSource;
use App\Exceptions\ApiException;
use App\Models\Clinic;
use App\Models\ClinicOnlineClosedDay;
use App\Models\SlotHold;
use App\Models\User;
use App\Services\V1\Clinic\ClinicDayLog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Closing one day to bookings from the public page.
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
     * Under the clinic-day lock that website holds and bookings re-check this
     * inside, so a patient part-way through cannot slip a booking or a hold
     * in alongside the close.
     */
    public function close(Clinic $clinic, string $date, ?User $by = null, ?ClinicDayChangeSource $source = null): ClinicOnlineClosedDay
    {
        $day = $this->assertNotPast($clinic, $date);

        return $this->lock->claim($clinic, Carbon::parse($day, $clinic->timezone)->startOfDay(), function () use ($clinic, $day, $by, $source): ClinicOnlineClosedDay {
            // Matched with whereDate: a date column reads back with a time on
            // some drivers, so an exact match would miss it.
            $closed = $clinic->onlineClosedDays()->whereDate('date', $day)->first();

            if ($closed === null) {
                try {
                    $closed = $clinic->onlineClosedDays()->create(['date' => $day, 'closed_by' => $by?->id]);
                    $this->log->record($clinic, $day, ClinicDayAction::ONLINE_CLOSED, $by, $source);
                } catch (UniqueConstraintViolationException) {
                    // The app retrying: closed by the other request.
                    $closed = $clinic->onlineClosedDays()->whereDate('date', $day)->firstOrFail();
                }
            }

            // After the row: a patient part-way through booking this day can
            // no longer finish, so their claim on a time stops greying it out
            // for the secretary.
            SlotHold::query()
                ->where('clinic_id', $clinic->id)
                ->where('source', BookingSource::PATIENT_WEB)
                ->whereDate('visit_date', $day)
                ->delete();

            return $closed;
        });
    }

    public function open(Clinic $clinic, string $date, ?User $by = null, ?ClinicDayChangeSource $source = null): void
    {
        $day = $this->day($clinic, $date);

        // Logged only when a row went: opening an open day changes nothing.
        if ($clinic->onlineClosedDays()->whereDate('date', $day)->delete() > 0) {
            $this->log->record($clinic, $day, ClinicDayAction::ONLINE_OPENED, $by, $source);
        }
    }

    public function isClosed(Clinic $clinic, string $date): bool
    {
        return $clinic->onlineClosedDays()->whereDate('date', $this->day($clinic, $date))->exists();
    }

    /**
     * The closed dates between two days, keyed by date for a cheap lookup.
     *
     * @return Collection<string, int>
     */
    public function closedBetween(Clinic $clinic, string $from, string $to): Collection
    {
        return $clinic->onlineClosedDays()
            ->whereDate('date', '>=', $this->day($clinic, $from))
            ->whereDate('date', '<=', $this->day($clinic, $to))
            ->pluck('date')
            ->map(static fn ($date) => Carbon::parse($date)->toDateString())
            ->flip();
    }

    /** What a crafted request for a closed day gets; the page never offers one. */
    public function assertOpen(Clinic $clinic, string $date): void
    {
        if ($this->isClosed($clinic, $date)) {
            throw ApiException::make(
                ApiErrorCode::CLINIC_CLOSED_THAT_DAY,
                __('booking.self_booking.online_closed_day'),
                details: ['reason' => 'online_closed'],
                http: 409,
            );
        }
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
