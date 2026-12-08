<?php

namespace App\Services\V1\Statistics;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Clinic;
use App\Models\ClinicHoliday;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Attendance and cancellations for one clinic over a date range: how many
 * patients came, cancelled or did not show, against how many visits the
 * doctor's working day had room for. Shown on the admin panel's Clinic
 * Statistics page beside its other cards.
 *
 * What is counted:
 *
 * - Only settled bookings: done (حضروا), cancelled (لغوا) and no-show
 *   (ما حضروش). One still booked, waiting or with the doctor is not settled
 *   yet and is left out, and counted in `undecided` instead.
 * - Days a holiday closed the booking's branch are left out — the doctor's
 *   travel, say — so cancellations forced by her absence are not counted
 *   against the patients.
 * - A day's working hours are its actual visits: from the first visit that
 *   kept its slot (done or no-show) to the end of the last, per branch,
 *   split where more than an hour passes between visits (a break between
 *   shifts is not working time).
 *   Capacity (المتاح للحجز) is how many visits fit in those hours, at the
 *   clinic's slot step, or else its most-booked visit length.
 *
 * Percentages follow the page's rule: below `min_sample` settled bookings a
 * percentage is null, never a number drawn from a handful of visits.
 */
class AttendanceStatistics
{
    /** Fallback when a clinic has neither a slot step nor a booked duration. */
    private const DEFAULT_SLOT_MINUTES = 10;

    /**
     * A longer gap between one kept visit's end and the next one's start is
     * a break between shifts, not working time: the day's hours split there.
     */
    private const SHIFT_GAP_MINUTES = 60;

    /** @return array<string, mixed> */
    public function for(Clinic $clinic, Carbon $from, Carbon $to, int $minSample): array
    {
        $from = $from->copy()->startOfDay();
        $to = $to->copy()->startOfDay();

        $bookings = Booking::query()
            ->forClinic($clinic->id)
            ->whereBetween('visit_date', [$from->toDateString(), $to->toDateString()])
            ->get(['id', 'branch_id', 'visit_date', 'status', 'start_at', 'end_at']);

        $closed = $this->closedDays($clinic, $from, $to);
        $bookings = $bookings->reject(
            fn (Booking $b) => $closed->has($b->visit_date->toDateString().'|'.$b->branch_id)
                || $closed->has($b->visit_date->toDateString().'|*'),
        );

        $settled = $bookings->filter(fn (Booking $b) => in_array($b->status, self::settledStatuses(), true));
        $slot = $this->slotMinutes($clinic, $settled);
        $today = $clinic->currentDay()->toDateString();

        $days = $settled
            ->groupBy(fn (Booking $b) => $b->visit_date->toDateString())
            ->sortKeys()
            ->map(fn (Collection $rows, string $date) => $this->day($clinic, $date, $rows, $slot, $today))
            ->values();

        $totals = $this->sum($days, $minSample);

        return [
            'state' => match (true) {
                $settled->isEmpty() => 'no_data',
                $settled->count() < $minSample => 'insufficient',
                default => 'ok',
            },
            'slot_minutes' => $slot,
            'undecided' => $bookings->count() - $settled->count(),
            'closed_days' => $closed->keys()->map(fn (string $key) => explode('|', $key)[0])->unique()->sort()->values()->all(),
            'totals' => $totals,
            'months' => $this->months($days, $from, $to, $minSample),
            'days' => $days->all(),
        ];
    }

    /** @return list<BookingStatus> */
    public static function settledStatuses(): array
    {
        return [BookingStatus::DONE, BookingStatus::CANCELLED, BookingStatus::NO_SHOW];
    }

    /**
     * @param  Collection<int, Booking>  $rows
     * @return array<string, mixed>
     */
    private function day(Clinic $clinic, string $date, Collection $rows, int $slot, string $today): array
    {
        $attended = $rows->where('status', BookingStatus::DONE)->count();
        $cancelled = $rows->where('status', BookingStatus::CANCELLED)->count();
        $noShow = $rows->where('status', BookingStatus::NO_SHOW)->count();

        // Per branch, and per shift within it: two branches, or a morning
        // and an evening, are separate stretches of work, not one span with
        // the hours between them counted as room for visits.
        $hours = $rows
            ->filter(fn (Booking $b) => in_array($b->status, [BookingStatus::DONE, BookingStatus::NO_SHOW], true)
                && $b->start_at !== null && $b->end_at !== null)
            ->groupBy('branch_id')
            ->flatMap(fn (Collection $kept) => $this->stretches($kept))
            ->sortBy('start')
            ->values();

        $capacity = (int) $hours->sum(
            fn (array $span) => intdiv((int) $span['start']->diffInMinutes($span['end']), $slot),
        );

        $ofCapacity = $capacity > 0 ? round($attended / $capacity * 100, 1) : null;
        $carbon = Carbon::parse($date, $clinic->timezone);

        return [
            'date' => $date,
            'label' => $carbon->locale(app()->getLocale())->isoFormat('D MMMM'),
            'weekday' => $carbon->locale(app()->getLocale())->isoFormat('dddd'),
            'hours' => $hours->map(fn (array $span) => $span['start']->format('H:i').' – '.$span['end']->format('H:i'))->all(),
            'capacity' => $capacity,
            'total' => $rows->count(),
            'attended' => $attended,
            'cancelled' => $cancelled,
            'no_show' => $noShow,
            'of_capacity' => $ofCapacity,
            'band' => match (true) {
                $ofCapacity === null => null,
                $ofCapacity >= 100 => 'full',
                $ofCapacity >= 90 => 'high',
                $ofCapacity >= 80 => 'mid',
                default => 'low',
            },
            // Today's numbers are still moving: said on the row, not hidden.
            'in_progress' => $date === $today,
        ];
    }

    /**
     * One branch's kept visits that day as stretches of work: a new stretch
     * starts after a gap of more than SHIFT_GAP_MINUTES.
     *
     * @param  Collection<int, Booking>  $kept
     * @return list<array{start: Carbon, end: Carbon}>
     */
    private function stretches(Collection $kept): array
    {
        $stretches = [];

        foreach ($kept->sortBy('start_at') as $booking) {
            $last = array_key_last($stretches);

            if ($last !== null && $booking->start_at->lte($stretches[$last]['end']->copy()->addMinutes(self::SHIFT_GAP_MINUTES))) {
                $stretches[$last]['end'] = $booking->end_at->max($stretches[$last]['end']);

                continue;
            }

            $stretches[] = ['start' => $booking->start_at, 'end' => $booking->end_at];
        }

        return $stretches;
    }

    /**
     * Totals over any set of days: the page's summary and each month's row.
     *
     * @param  Collection<int, array<string, mixed>>  $days
     * @return array<string, mixed>
     */
    private function sum(Collection $days, int $minSample): array
    {
        $workingDays = $days->where('capacity', '>', 0)->count();
        $capacity = (int) $days->sum('capacity');
        $attended = (int) $days->sum('attended');
        $cancelled = (int) $days->sum('cancelled');
        $noShow = (int) $days->sum('no_show');
        $total = $attended + $cancelled + $noShow;

        $percent = fn (int $hits): ?float => $total >= $minSample ? round($hits / $total * 100, 1) : null;

        return [
            'working_days' => $workingDays,
            'capacity' => $capacity,
            'avg_capacity' => $workingDays > 0 ? round($capacity / $workingDays, 1) : null,
            'total' => $total,
            'attended' => $attended,
            'cancelled' => $cancelled,
            'no_show' => $noShow,
            'attended_pct' => $percent($attended),
            'cancelled_pct' => $percent($cancelled),
            'no_show_pct' => $percent($noShow),
            'lost_pct' => $percent($cancelled + $noShow),
            'avg_attended' => $workingDays > 0 ? round($attended / $workingDays, 1) : null,
            'of_capacity' => $capacity > 0 && $total >= $minSample ? round($attended / $capacity * 100, 1) : null,
        ];
    }

    /**
     * One row per calendar month the range touches. A month the range only
     * partly covers says which days, so «ديسمبر (1 – 7)» is not read as the
     * whole of December.
     *
     * @param  Collection<int, array<string, mixed>>  $days
     * @return list<array<string, mixed>>
     */
    private function months(Collection $days, Carbon $from, Carbon $to, int $minSample): array
    {
        return $days
            ->groupBy(fn (array $day) => substr($day['date'], 0, 7))
            ->map(function (Collection $rows, string $month) use ($from, $to, $minSample): array {
                $start = Carbon::parse($month.'-01');
                $end = $start->copy()->endOfMonth()->startOfDay();
                $first = $start->lt($from) ? $from : $start;
                $last = $end->gt($to) ? $to : $end;

                return [
                    'month' => $month,
                    'name' => $start->locale(app()->getLocale())->isoFormat('MMMM'),
                    'first_day' => $first->day,
                    'last_day' => $last->day,
                    'partial' => $first->day !== 1 || $last->day !== $end->day,
                    'starts_late' => $first->day !== 1,
                ] + $this->sum($rows, $minSample);
            })
            ->values()
            ->all();
    }

    /**
     * Holidays in the range, as `date|branch` keys; `date|*` closes every
     * branch.
     *
     * @return Collection<string, true>
     */
    private function closedDays(Clinic $clinic, Carbon $from, Carbon $to): Collection
    {
        return ClinicHoliday::query()
            ->where('clinic_id', $clinic->id)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->get(['date', 'branch_id'])
            ->mapWithKeys(fn (ClinicHoliday $h) => [$h->date->toDateString().'|'.($h->branch_id ?? '*') => true]);
    }

    /**
     * The length of one visit slot: the clinic's fixed step if it has one,
     * otherwise the length its kept visits most often had.
     *
     * @param  Collection<int, Booking>  $settled
     */
    private function slotMinutes(Clinic $clinic, Collection $settled): int
    {
        if ($clinic->slot_step_minutes) {
            return max(1, (int) $clinic->slot_step_minutes);
        }

        $lengths = $settled
            ->filter(fn (Booking $b) => $b->start_at !== null && $b->end_at !== null)
            ->map(fn (Booking $b) => (int) $b->start_at->diffInMinutes($b->end_at))
            ->filter(fn (int $minutes) => $minutes > 0)
            ->countBy()
            ->sortDesc();

        return (int) ($lengths->keys()->first() ?? self::DEFAULT_SLOT_MINUTES);
    }
}
