<?php

namespace App\Services\V1\Dashboard;

use App\Enums\BookingStatus;
use App\Enums\CancelReason;
use App\Enums\ReviewRating;
use App\Enums\WaitingListStatus;
use App\Models\Booking;
use App\Models\BookingReview;
use App\Models\Branch;
use App\Models\Clinic;
use App\Models\OutboundMessage;
use App\Models\User;
use App\Models\WaitingListEntry;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\RetentionService;
use App\Services\Reports\RevenueService;
use App\Services\V1\Branches\BranchService;
use App\Services\V1\Messaging\WhatsAppMessagingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The numbers on the doctor's dashboard (the `doctor` Filament panel): every
 * clinic the doctor owns, or one of them — all its branches or one — over one
 * period.
 *
 * Every figure follows the rules the clinic app and the reports use: revenue
 * is RevenueService's (completed visits at their booked price), retention is
 * RetentionService's, bookings are counted by their visit date. The per-clinic
 * methods take one clinic and its branches (null: all of them); the `*For()`
 * methods take a selection — each clinic with its branches — and add the
 * clinics up, working every rate out again from the summed counts.
 *
 * Registered scoped: one instance per request, so the widgets of one page
 * share each lookup and each figure instead of asking again.
 */
class DoctorDashboardService
{
    /** The period choices, in order. */
    public const PERIODS = ['today', 'this_week', 'this_month', 'last_30_days', 'last_90_days'];

    public const DEFAULT_PERIOD = 'this_month';

    /** Statuses at which a WhatsApp message left for the patient's phone. */
    private const SENT = ['sent', 'delivered', 'read'];

    /** @var array<string, mixed> */
    private array $memo = [];

    public function __construct(
        private readonly RevenueService $revenue,
        private readonly RetentionService $retention,
        private readonly BranchService $branchService,
    ) {}

    /** @return array<string, string> period key => label */
    public function periods(): array
    {
        return collect(self::PERIODS)
            ->mapWithKeys(fn (string $key) => [$key => __('doctor_panel.period.'.$key)])
            ->all();
    }

    public function period(Clinic $clinic, ?string $key): ReportPeriod
    {
        $key = in_array($key, self::PERIODS, true) ? $key : self::DEFAULT_PERIOD;

        return $this->remember("period:{$clinic->id}:{$key}", function () use ($clinic, $key) {
            $today = Carbon::now($clinic->timezone)->startOfDay();

            return match ($key) {
                'today' => ReportPeriod::today($clinic),
                'this_week' => ReportPeriod::thisWeek($clinic),
                'last_30_days' => ReportPeriod::between($today->copy()->subDays(29), $today, 'last_30_days'),
                'last_90_days' => ReportPeriod::between($today->copy()->subDays(89), $today, 'last_90_days'),
                default => ReportPeriod::thisMonth($clinic),
            };
        });
    }

    /*
    |--------------------------------------------------------------------------
    | What is read
    |--------------------------------------------------------------------------
    */

    /**
     * The clinics that are this doctor's own and on — never one the login is
     * linked to as staff.
     *
     * @return EloquentCollection<int, Clinic>
     */
    public function clinics(User $user): EloquentCollection
    {
        return $this->remember("clinics:{$user->id}", fn () => $user->isOwner()
            ? $user->ownedClinics()->orderBy('clinics.id')->get()
            : new EloquentCollection);
    }

    /**
     * What the filters select: each clinic read, with the branches read at it
     * (null: all of them). A clinic that is not the doctor's means all of
     * theirs; a branch is only ever chosen within one clinic.
     *
     * @return list<array{clinic: Clinic, branches: list<int>|null}>
     */
    public function selection(User $user, mixed $clinicId, mixed $branchId): array
    {
        $clinics = $this->clinics($user);
        $chosen = is_numeric($clinicId) ? $clinics->firstWhere('id', (int) $clinicId) : null;

        if ($chosen === null && $clinics->count() === 1) {
            $chosen = $clinics->first();
        }

        if ($chosen !== null) {
            return [['clinic' => $chosen, 'branches' => $this->scope($chosen, $branchId)]];
        }

        return $clinics->map(fn (Clinic $clinic) => ['clinic' => $clinic, 'branches' => null])->values()->all();
    }

    /**
     * The clinic's branches, active first.
     *
     * @return EloquentCollection<int, Branch>
     */
    public function branches(Clinic $clinic): EloquentCollection
    {
        return $this->remember("branches:{$clinic->id}", fn () => $clinic->branches()->reorder()
            ->orderByDesc('is_active')->orderBy('sort_order')->orderBy('id')->get());
    }

    /**
     * The branches the filter offers: once multi-branch is on and the clinic
     * has more than one.
     *
     * @return Collection<int, Branch>
     */
    public function branchChoices(Clinic $clinic): Collection
    {
        $branches = $this->branches($clinic);

        return $this->branchService->canAdd() && $branches->count() > 1 ? $branches : collect();
    }

    /**
     * One branch of the clinic's, or null for the whole clinic. The doctor
     * reads every branch of their own clinic.
     *
     * @return list<int>|null
     */
    public function scope(Clinic $clinic, mixed $branchId): ?array
    {
        $id = is_numeric($branchId) ? (int) $branchId : 0;

        return $id > 0 && $this->branchChoices($clinic)->contains('id', $id) ? [$id] : null;
    }

    /*
    |--------------------------------------------------------------------------
    | One clinic
    |--------------------------------------------------------------------------
    */

    /**
     * Bookings by status over the period; today's; and those still to come.
     *
     * @param  list<int>|null  $branchIds
     * @return array{total: int, done: int, no_show: int, cancelled: int, upcoming: int, no_show_rate: ?float, today: int}
     */
    public function bookings(Clinic $clinic, ?array $branchIds, ReportPeriod $period): array
    {
        return $this->remember($this->key('bookings', $clinic, $branchIds, $period), function () use ($clinic, $branchIds, $period) {
            $counts = $this->bookingsIn($clinic, $branchIds, $period->from, $period->to)
                ->selectRaw('status, count(*) as aggregate')
                ->groupBy('status')
                ->pluck('aggregate', 'status')
                ->map(fn ($n) => (int) $n);

            $done = $counts[BookingStatus::DONE->value] ?? 0;
            $noShow = $counts[BookingStatus::NO_SHOW->value] ?? 0;
            $today = Carbon::now($clinic->timezone)->toDateString();

            return [
                'total' => $counts->sum(),
                'done' => $done,
                'no_show' => $noShow,
                'cancelled' => $counts[BookingStatus::CANCELLED->value] ?? 0,
                // Booked from today on, whatever the period: the work ahead.
                'upcoming' => Booking::query()
                    ->where('clinic_id', $clinic->id)
                    ->when($branchIds !== null, fn (Builder $q) => $q->whereIn('branch_id', $branchIds))
                    ->where('visit_date', '>=', $today)
                    ->whereIn('status', BookingStatus::pending())
                    ->count(),
                // Of the visits that were due and decided: seen or missed.
                'no_show_rate' => $done + $noShow === 0 ? null : round($noShow / ($done + $noShow) * 100, 1),
                'today' => $this->bookingsIn($clinic, $branchIds, Carbon::parse($today), Carbon::parse($today))
                    ->where('status', '!=', BookingStatus::CANCELLED)
                    ->count(),
            ];
        });
    }

    /**
     * Day by day over the period: visits done, missed and cancelled, keyed by
     * the clinic's own date.
     *
     * @param  list<int>|null  $branchIds
     * @return array<string, array{done: int, no_show: int, cancelled: int}>
     */
    public function daily(Clinic $clinic, ?array $branchIds, ReportPeriod $period): array
    {
        return $this->remember($this->key('daily', $clinic, $branchIds, $period), function () use ($clinic, $branchIds, $period) {
            $rows = $this->bookingsIn($clinic, $branchIds, $period->from, $period->to)
                ->whereIn('status', [BookingStatus::DONE, BookingStatus::NO_SHOW, BookingStatus::CANCELLED])
                ->selectRaw('visit_date, status, count(*) as aggregate')
                ->groupBy('visit_date', 'status')
                ->get();

            $days = [];

            for ($day = $period->from->copy(); $day->lte($period->to); $day->addDay()) {
                $days[$day->toDateString()] = ['done' => 0, 'no_show' => 0, 'cancelled' => 0];
            }

            foreach ($rows as $row) {
                $date = Carbon::parse($row->getRawOriginal('visit_date'))->toDateString();
                $status = $row->status instanceof BookingStatus ? $row->status->value : (string) $row->status;

                if (isset($days[$date][$status])) {
                    $days[$date][$status] += (int) $row->aggregate;
                }
            }

            return $days;
        });
    }

    /**
     * @param  list<int>|null  $branchIds
     * @return array<string, mixed> RevenueService::forPeriod()
     */
    public function revenue(Clinic $clinic, ?array $branchIds, ReportPeriod $period): array
    {
        return $this->remember($this->key('revenue', $clinic, $branchIds, $period),
            fn () => $this->revenue->forPeriod($clinic, $period, $branchIds));
    }

    /**
     * @param  list<int>|null  $branchIds
     * @return array<string, mixed> RetentionService::forPeriod()
     */
    public function patients(Clinic $clinic, ?array $branchIds, ReportPeriod $period): array
    {
        return $this->remember($this->key('patients', $clinic, $branchIds, $period),
            fn () => $this->retention->forPeriod($clinic, $period, $branchIds));
    }

    /**
     * Waiting lists, emergencies, WhatsApp and what patients said.
     *
     * @param  list<int>|null  $branchIds
     * @return array{waiting: int, emergency_cancelled: int, delay_notices: int, whatsapp_sent: int, whatsapp_failed: int, reviews: int, satisfied: int, satisfied_percent: ?int}
     */
    public function operations(Clinic $clinic, ?array $branchIds, ReportPeriod $period): array
    {
        return $this->remember($this->key('operations', $clinic, $branchIds, $period), function () use ($clinic, $branchIds, $period) {
            [$fromApp, $toApp] = $this->appRange($clinic, $period);

            // A message about a booking is that booking's branch's; one about
            // none (an announcement, the doctor's report) is the clinic's, so
            // a branch's figures leave those out.
            $messages = OutboundMessage::query()
                ->where('clinic_id', $clinic->id)
                ->whereBetween('created_at', [$fromApp, $toApp])
                ->when($branchIds !== null, fn (Builder $q) => $q->whereIn('booking_id', $this->bookingIdsAt($branchIds)))
                ->selectRaw('status, template_key, count(*) as aggregate')
                ->groupBy('status', 'template_key')
                ->get();

            $sent = $messages->whereIn('status', self::SENT);
            $reviews = $this->ratings($clinic, $branchIds, $period);

            return [
                'waiting' => WaitingListEntry::query()
                    ->where('clinic_id', $clinic->id)
                    ->when($branchIds !== null, fn (Builder $q) => $q->whereIn('branch_id', $branchIds))
                    ->where('status', WaitingListStatus::WAITING)
                    ->where('visit_date', '>=', Carbon::now($clinic->timezone)->toDateString())
                    ->count(),
                'emergency_cancelled' => $this->bookingsIn($clinic, $branchIds, $period->from, $period->to)
                    ->where('status', BookingStatus::CANCELLED)
                    ->where('cancel_reason', CancelReason::EMERGENCY)
                    ->count(),
                'delay_notices' => (int) $sent->where('template_key', WhatsAppMessagingService::DELAYED_KEY)->sum('aggregate'),
                'whatsapp_sent' => (int) $sent->sum('aggregate'),
                'whatsapp_failed' => (int) $messages->where('status', 'failed')->sum('aggregate'),
            ] + $reviews;
        });
    }

    /**
     * Each branch read, side by side: three grouped queries for the whole
     * clinic rather than every figure again per branch.
     *
     * @param  list<int>|null  $branchIds
     * @return list<array{id: int, name: string, active: bool, total: int, done: int, no_show_rate: ?float, revenue: float, satisfied_percent: ?int}>
     */
    public function byBranch(Clinic $clinic, ?array $branchIds, ReportPeriod $period): array
    {
        $branches = $this->branches($clinic)
            ->when($branchIds !== null, fn ($all) => $all->whereIn('id', $branchIds));

        $counts = $this->bookingsIn($clinic, $branchIds, $period->from, $period->to)
            ->selectRaw('branch_id, status, count(*) as aggregate, sum(price) as revenue')
            ->groupBy('branch_id', 'status')
            ->get()
            ->groupBy('branch_id');

        $ratings = BookingReview::query()
            ->join('bookings', 'bookings.id', '=', 'booking_reviews.booking_id')
            ->where('booking_reviews.clinic_id', $clinic->id)
            ->when($branchIds !== null, fn (Builder $q) => $q->whereIn('bookings.branch_id', $branchIds))
            ->whereBetween('booking_reviews.submitted_at', $this->wallRange($period))
            ->selectRaw('bookings.branch_id, booking_reviews.rating, count(*) as aggregate')
            ->groupBy('bookings.branch_id', 'booking_reviews.rating')
            ->get()
            ->groupBy('branch_id');

        return $branches->map(function (Branch $branch) use ($counts, $ratings) {
            $rows = $counts->get($branch->id, collect());
            $count = fn (BookingStatus $status) => (int) $rows->first(fn ($r) => $this->statusOf($r) === $status->value)?->aggregate;
            $done = $count(BookingStatus::DONE);
            $noShow = $count(BookingStatus::NO_SHOW);
            $rated = $ratings->get($branch->id, collect());
            $reviews = (int) $rated->sum('aggregate');
            $satisfied = (int) $rated->filter(fn ($r) => in_array($this->ratingOf($r), [ReviewRating::VERY_GOOD->value, ReviewRating::GOOD->value], true))->sum('aggregate');

            return [
                'id' => $branch->id,
                'name' => $branch->name,
                'active' => (bool) $branch->is_active,
                'total' => (int) $rows->sum('aggregate'),
                'done' => $done,
                'no_show_rate' => $done + $noShow === 0 ? null : round($noShow / ($done + $noShow) * 100, 1),
                // RevenueService's rule: completed visits at their booked price.
                'revenue' => round((float) $rows->first(fn ($r) => $this->statusOf($r) === BookingStatus::DONE->value)?->revenue, 2),
                'satisfied_percent' => $reviews === 0 ? null : (int) round($satisfied / $reviews * 100),
            ];
        })->values()->all();
    }

    /*
    |--------------------------------------------------------------------------
    | A selection of clinics, added up
    |--------------------------------------------------------------------------
    */

    /**
     * @param  list<array{clinic: Clinic, branches: list<int>|null}>  $selection
     * @return array{total: int, done: int, no_show: int, cancelled: int, upcoming: int, no_show_rate: ?float, today: int}
     */
    public function bookingsFor(array $selection, ?string $periodKey): array
    {
        $sum = $this->sum($selection, fn (Clinic $c, ?array $b) => $this->bookings($c, $b, $this->period($c, $periodKey)), ['no_show_rate'])
            + ['total' => 0, 'done' => 0, 'no_show' => 0, 'cancelled' => 0, 'upcoming' => 0, 'today' => 0];
        $sum['no_show_rate'] = $sum['done'] + $sum['no_show'] === 0 ? null : round($sum['no_show'] / ($sum['done'] + $sum['no_show']) * 100, 1);

        return $sum;
    }

    /**
     * Day by day, the clinics added up by date — each clinic's days are its
     * own, so clinics in other timezones still line up on the same date.
     *
     * @param  list<array{clinic: Clinic, branches: list<int>|null}>  $selection
     * @return array{labels: list<string>, done: list<int>, no_show: list<int>, cancelled: list<int>}
     */
    public function dailyFor(array $selection, ?string $periodKey): array
    {
        $days = [];

        foreach ($selection as ['clinic' => $clinic, 'branches' => $branches]) {
            foreach ($this->daily($clinic, $branches, $this->period($clinic, $periodKey)) as $date => $counts) {
                foreach ($counts as $status => $n) {
                    $days[$date][$status] = ($days[$date][$status] ?? 0) + $n;
                }
            }
        }

        ksort($days);
        $series = ['labels' => [], 'done' => [], 'no_show' => [], 'cancelled' => []];

        foreach ($days as $date => $counts) {
            $series['labels'][] = Carbon::parse($date)->locale(app()->getLocale())->isoFormat('D MMM');

            foreach (['done', 'no_show', 'cancelled'] as $status) {
                $series[$status][] = $counts[$status] ?? 0;
            }
        }

        return $series;
    }

    /**
     * The change is worked out over the clinics that earned something in the
     * period before: a clinic that just opened would otherwise show as growth.
     *
     * @param  list<array{clinic: Clinic, branches: list<int>|null}>  $selection
     * @return array{total: float, count: int, previous_total: float, change_percent: ?float, direction: ?string, compared: int, clinics: int}
     */
    public function revenueFor(array $selection, ?string $periodKey): array
    {
        $total = 0.0;
        $count = 0;
        $comparedNow = 0.0;
        $comparedBefore = 0.0;
        $compared = 0;

        foreach ($selection as ['clinic' => $clinic, 'branches' => $branches]) {
            $r = $this->revenue($clinic, $branches, $this->period($clinic, $periodKey));
            $total += $r['total'];
            $count += $r['count'];

            if ($r['previous_total'] > 0) {
                $comparedNow += $r['total'];
                $comparedBefore += $r['previous_total'];
                $compared++;
            }
        }

        $change = $comparedBefore <= 0.0 ? null : round(($comparedNow - $comparedBefore) / $comparedBefore * 100, 1);

        return [
            'total' => round($total, 2),
            'count' => $count,
            'previous_total' => round($comparedBefore, 2),
            // RevenueService's rule: growth from nothing is not a percentage.
            'change_percent' => $change,
            'direction' => $change === null ? null : ($change > 0 ? 'up' : ($change < 0 ? 'down' : 'flat')),
            'compared' => $compared,
            'clinics' => count($selection),
        ];
    }

    /**
     * @param  list<array{clinic: Clinic, branches: list<int>|null}>  $selection
     * @return array{cohort_size: int, returned_count: int, first_visit_only_count: int, maturing_count: int, total_patients: int, return_rate: ?float}
     */
    public function patientsFor(array $selection, ?string $periodKey): array
    {
        $sum = ['cohort_size' => 0, 'returned_count' => 0, 'first_visit_only_count' => 0, 'maturing_count' => 0, 'total_patients' => 0];

        foreach ($selection as ['clinic' => $clinic, 'branches' => $branches]) {
            $p = $this->patients($clinic, $branches, $this->period($clinic, $periodKey));

            foreach (array_keys($sum) as $key) {
                $sum[$key] += $p[$key];
            }
        }

        // RetentionService's rate, out of the whole cohort; but not while no
        // patient of it has been seen long enough ago to tell.
        $judged = $sum['returned_count'] + $sum['first_visit_only_count'];

        return $sum + [
            'return_rate' => $judged === 0 ? null : round($sum['returned_count'] / $sum['cohort_size'] * 100, 1),
        ];
    }

    /**
     * @param  list<array{clinic: Clinic, branches: list<int>|null}>  $selection
     * @return array{waiting: int, emergency_cancelled: int, delay_notices: int, whatsapp_sent: int, whatsapp_failed: int, reviews: int, satisfied: int, satisfied_percent: ?int}
     */
    public function operationsFor(array $selection, ?string $periodKey): array
    {
        $sum = $this->sum($selection, fn (Clinic $c, ?array $b) => $this->operations($c, $b, $this->period($c, $periodKey)), ['satisfied_percent'])
            + ['waiting' => 0, 'emergency_cancelled' => 0, 'delay_notices' => 0, 'whatsapp_sent' => 0, 'whatsapp_failed' => 0, 'reviews' => 0, 'satisfied' => 0];
        $sum['satisfied_percent'] = $sum['reviews'] === 0 ? null : (int) round($sum['satisfied'] / $sum['reviews'] * 100);

        return $sum;
    }

    /**
     * Side by side: the clinics when several are read, else the one clinic's
     * branches. Each clinic's row reuses the figures the widgets above read.
     *
     * @param  list<array{clinic: Clinic, branches: list<int>|null}>  $selection
     * @return array{by: string, rows: list<array{id: int, name: string, active: bool, total: int, done: int, no_show_rate: ?float, revenue: float, satisfied_percent: ?int}>}
     */
    public function comparisonFor(array $selection, ?string $periodKey): array
    {
        if (count($selection) === 1) {
            ['clinic' => $clinic, 'branches' => $branches] = $selection[0];

            return ['by' => 'branch', 'rows' => $this->byBranch($clinic, $branches, $this->period($clinic, $periodKey))];
        }

        $rows = [];

        foreach ($selection as $one) {
            $period = $this->period($one['clinic'], $periodKey);
            $bookings = $this->bookings($one['clinic'], $one['branches'], $period);

            $rows[] = [
                'id' => $one['clinic']->id,
                'name' => $one['clinic']->name,
                'active' => true,
                'total' => $bookings['total'],
                'done' => $bookings['done'],
                'no_show_rate' => $bookings['no_show_rate'],
                'revenue' => $this->revenue($one['clinic'], $one['branches'], $period)['total'],
                'satisfied_percent' => $this->operations($one['clinic'], $one['branches'], $period)['satisfied_percent'],
            ];
        }

        return ['by' => 'clinic', 'rows' => $rows];
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /**
     * The period's reviews: how many, and how many were satisfied.
     *
     * @param  list<int>|null  $branchIds
     * @return array{reviews: int, satisfied: int, satisfied_percent: ?int}
     */
    private function ratings(Clinic $clinic, ?array $branchIds, ReportPeriod $period): array
    {
        $ratings = BookingReview::query()
            ->where('clinic_id', $clinic->id)
            ->whereBetween('submitted_at', $this->wallRange($period))
            ->when($branchIds !== null, fn (Builder $q) => $q->whereIn('booking_id', $this->bookingIdsAt($branchIds)))
            ->selectRaw('rating, count(*) as aggregate')
            ->groupBy('rating')
            ->get();

        $reviews = (int) $ratings->sum('aggregate');
        $satisfied = (int) $ratings->filter(fn ($r) => in_array($this->ratingOf($r), [ReviewRating::VERY_GOOD->value, ReviewRating::GOOD->value], true))->sum('aggregate');

        return [
            'reviews' => $reviews,
            'satisfied' => $satisfied,
            'satisfied_percent' => $reviews === 0 ? null : (int) round($satisfied / $reviews * 100),
        ];
    }

    /**
     * Each clinic's figures added up, key by key; `$skip` are worked out
     * again by the caller.
     *
     * @param  list<array{clinic: Clinic, branches: list<int>|null}>  $selection
     * @param  callable(Clinic, ?array): array<string, int|float|null>  $each
     * @param  list<string>  $skip
     * @return array<string, int|float|null>
     */
    private function sum(array $selection, callable $each, array $skip): array
    {
        $sum = [];

        foreach ($selection as ['clinic' => $clinic, 'branches' => $branches]) {
            foreach ($each($clinic, $branches) as $key => $value) {
                if (! in_array($key, $skip, true)) {
                    $sum[$key] = ($sum[$key] ?? 0) + $value;
                }
            }
        }

        return $sum;
    }

    /**
     * @param  list<int>|null  $branchIds
     * @return Builder<Booking>
     */
    private function bookingsIn(Clinic $clinic, ?array $branchIds, Carbon $from, Carbon $to): Builder
    {
        return Booking::query()
            ->where('clinic_id', $clinic->id)
            ->when($branchIds !== null, fn (Builder $q) => $q->whereIn('branch_id', $branchIds))
            ->whereBetween('visit_date', [$from->toDateString(), $to->toDateString()]);
    }

    /**
     * @param  list<int>  $branchIds
     * @return Builder<Booking>
     */
    private function bookingIdsAt(array $branchIds): Builder
    {
        return Booking::query()->select('id')->whereIn('branch_id', $branchIds);
    }

    /**
     * The period's clinic days in the application's clock, which
     * `created_at` is written in.
     *
     * @return array{0: string, 1: string}
     */
    private function appRange(Clinic $clinic, ReportPeriod $period): array
    {
        $tz = config('app.timezone');

        return [
            Carbon::parse($period->from->toDateString(), $clinic->timezone)->startOfDay()->setTimezone($tz)->format('Y-m-d H:i:s'),
            Carbon::parse($period->to->toDateString(), $clinic->timezone)->endOfDay()->setTimezone($tz)->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * The period as the clinic's wall clock, which `submitted_at` is written
     * in (as ClinicStatisticsService reads it).
     *
     * @return array{0: string, 1: string}
     */
    private function wallRange(ReportPeriod $period): array
    {
        return [$period->from->toDateString().' 00:00:00', $period->to->toDateString().' 23:59:59'];
    }

    private function statusOf(mixed $row): string
    {
        return $row->status instanceof BookingStatus ? $row->status->value : (string) $row->status;
    }

    private function ratingOf(mixed $row): string
    {
        return $row->rating instanceof ReviewRating ? $row->rating->value : (string) $row->rating;
    }

    /** @param  list<int>|null  $branchIds */
    private function key(string $what, Clinic $clinic, ?array $branchIds, ReportPeriod $period): string
    {
        return $what.':'.$clinic->id.':'.($branchIds === null ? '*' : implode(',', $branchIds)).':'.$period->key.':'.$period->from->toDateString();
    }

    /**
     * @template T
     *
     * @param  callable(): T  $compute
     * @return T
     */
    private function remember(string $key, callable $compute): mixed
    {
        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = $compute();
        }

        return $this->memo[$key];
    }
}
