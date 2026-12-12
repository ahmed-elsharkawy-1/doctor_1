<?php

namespace App\Models;

use App\Enums\BookingStatus;
use App\Enums\DayOfWeek;
use App\Support\BranchName;
use Database\Factories\ClinicFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

class Clinic extends Model
{
    /** @use HasFactory<ClinicFactory> */
    use HasFactory;

    protected $fillable = [
        'specialty_id',
        'slug',
        'name',
        'address',
        'city',
        'latitude',
        'longitude',
        'phone',
        'timezone',
        'country_code',
        'booking_window_days',
        'patient_booking_window_days',
        'first_visit_only_days',
        'slot_step_minutes',
        'patient_arrival_lead_minutes',
        'tracking_estimate_enabled',
        'tracking_delay_reduction_minutes',
        'tracking_delay_threshold_minutes',
        'reminder_time',
        'daily_reminder_enabled',
        'daily_reminder_min_hours',
        'reminder_position',
        'pre_visit_reminder_enabled',
        'whatsapp_cancel_cutoff_minutes',
        'self_booking_enabled',
        'otp_required',
        'no_show_block_enabled',
        'overbooking_enabled',
        'overbooking_daily_cap',
        'reliability_classes_enabled',
        'duplicate_alerts_enabled',
        'shared_phones_enabled',
        'device_detection_enabled',
        'waiting_list_enabled',
        'waiting_list_max_per_day',
        'whatsapp_enabled',
        'reports_enabled',
        'is_test',
        'is_active',
    ];

    /**
     * A clinic's address is printed on posters, so the old one keeps working
     * whenever it changes. Kept here rather than in the panel so a seeder or a
     * tinker fix cannot change a slug without leaving the redirect behind.
     */
    protected static function booted(): void
    {
        // Every clinic has at least one branch (ELA-16). Kept on the model,
        // like the slug redirect below, so no way of creating a clinic (the
        // panel, onboarding, a seeder, a factory) can leave one without it.
        static::created(function (self $clinic): void {
            $clinic->branches()->create([
                'name' => BranchName::forFirstBranch($clinic->address, $clinic->city, $clinic->name),
                'is_active' => true,
                // The clinic's own list, which the operator's switch decides;
                // branches added later start without one (ELA-21).
                'waiting_list_enabled' => true,
                'sort_order' => 0,
            ]);
        });

        static::updated(function (self $clinic): void {
            if (! $clinic->wasChanged('slug')) {
                return;
            }

            $previous = $clinic->getOriginal('slug');

            if (filled($previous)) {
                ClinicSlugRedirect::query()->firstOrCreate(
                    ['slug' => $previous],
                    ['clinic_id' => $clinic->id],
                );
            }

            // Taking back an address this clinic used before: it is the live
            // one again, not a redirect to itself.
            $clinic->slugRedirects()->where('slug', $clinic->slug)->delete();
        });
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'self_booking_enabled' => 'boolean',
            'otp_required' => 'boolean',
            'no_show_block_enabled' => 'boolean',
            'overbooking_enabled' => 'boolean',
            'overbooking_daily_cap' => 'integer',
            'reliability_classes_enabled' => 'boolean',
            'duplicate_alerts_enabled' => 'boolean',
            'shared_phones_enabled' => 'boolean',
            'device_detection_enabled' => 'boolean',
            'waiting_list_enabled' => 'boolean',
            'waiting_list_max_per_day' => 'integer',
            'whatsapp_enabled' => 'boolean',
            'reports_enabled' => 'boolean',
            'is_test' => 'boolean',
            'booking_window_days' => 'integer',
            'patient_booking_window_days' => 'integer',
            'first_visit_only_days' => 'integer',
            'slot_step_minutes' => 'integer',
            'patient_arrival_lead_minutes' => 'integer',
            'tracking_estimate_enabled' => 'boolean',
            'tracking_delay_reduction_minutes' => 'integer',
            'tracking_delay_threshold_minutes' => 'integer',
            'daily_reminder_enabled' => 'boolean',
            'daily_reminder_min_hours' => 'integer',
            'reminder_position' => 'integer',
            'pre_visit_reminder_enabled' => 'boolean',
            'whatsapp_cancel_cutoff_minutes' => 'integer',
        ];
    }

    /**
     * Whether this clinic's patients see the expected time on their tracking
     * page — the delay notice, the arrival notice, the estimate box — and the
     * secretary sees it in the queue search. The platform switch is the
     * master; under it a super admin turns each clinic on, off until then.
     */
    public function showsTrackingEstimate(): bool
    {
        return (bool) config('clinic.tracking.show_estimate')
            && $this->tracking_estimate_enabled === true;
    }

    /**
     * Minutes taken off the estimated lateness before the tracking page shows
     * it. The column is this clinic's override, the config the default.
     */
    public function trackingDelayReductionMinutes(): int
    {
        return $this->tracking_delay_reduction_minutes
            ?? (int) config('clinic.tracking.delay.reduction_minutes');
    }

    /** A shown delay must be more than this for the notice to appear at all. */
    public function trackingDelayThresholdMinutes(): int
    {
        return $this->tracking_delay_threshold_minutes
            ?? (int) config('clinic.tracking.delay.threshold_minutes');
    }

    /**
     * How many days ahead a patient may book for themselves.
     *
     * The column is the per-clinic override and the config value is the system
     * default, which is the convention everything else here follows. Null
     * therefore means "the platform's default", not "the same as the clinic's
     * own window" — a clinic nobody has tuned should still keep the secretary
     * some room rather than opening the whole horizon to the public page.
     *
     * Clamped here rather than only validated on the form: a seeder, an import
     * or a hand-written SQL fix must never be able to open the public page
     * further ahead than the clinic itself takes bookings.
     */
    public function patientBookingWindowDays(): int
    {
        $window = $this->patient_booking_window_days
            ?: (int) config('clinic.defaults.patient_booking_window_days');

        return (int) max(1, min($window, $this->booking_window_days));
    }

    /**
     * The clinic-local time the daily reminder goes out, `HH:MM`.
     *
     * The column is authoritative; config is only the fallback for a row that
     * predates the setting or was written by hand.
     */
    public function reminderTime(): string
    {
        $time = trim((string) $this->reminder_time);

        return $time === '' ? (string) config('clinic.defaults.reminder_time', '11:00') : $time;
    }

    /**
     * When the morning reminder goes out on this day, in the clinic's time.
     *
     * The clinic's reminder time, unless the day opens too soon after it:
     * then early enough to leave `daily_reminder_lead_hours` before the first
     * period — never before `daily_reminder_earliest`, and never later than
     * the clinic's own time. A closed day keeps the clinic's time; nobody is
     * booked on it anyway.
     *
     * With branches, the day opens when the earliest branch open that day
     * does: one reminder run covers them all, and a later branch's patients
     * are simply reminded earlier than they need be.
     */
    public function dailyReminderAt(Carbon $day): Carbon
    {
        $date = $day->toDateString();
        $set = Carbon::parse($date.' '.$this->reminderTime(), $this->timezone);

        $opens = $this->opensOn($day);

        if ($opens === null) {
            return $set;
        }

        $lead = $opens->copy()->subHours(max(0, (int) config('clinic.defaults.daily_reminder_lead_hours', 6)));

        if ($lead->gte($set)) {
            return $set;
        }

        $earliest = Carbon::parse($date.' '.config('clinic.defaults.daily_reminder_earliest', '08:00'), $this->timezone);

        return $lead->max($earliest->min($set));
    }

    /**
     * Whether the morning reminder, with its Confirm/Cancel buttons, goes to
     * this clinic's patients. A super admin's switch, off until turned on,
     * and only ever on while the clinic sends WhatsApp at all.
     */
    public function sendsDailyReminder(): bool
    {
        return $this->sendsWhatsApp() && $this->daily_reminder_enabled === true;
    }

    /** The same switch, for the reminder shortly before the visit. */
    public function sendsPreVisitReminder(): bool
    {
        return $this->sendsWhatsApp() && $this->pre_visit_reminder_enabled === true;
    }

    /**
     * How many hours before the reminder time a booking must have been made
     * to get the morning reminder. 0 means made any time before it.
     */
    public function dailyReminderMinHours(): int
    {
        return max(0, (int) ($this->daily_reminder_min_hours
            ?? config('clinic.defaults.daily_reminder_min_hours', 12)));
    }

    /**
     * The turn alert goes out when this many patients or fewer are still ahead.
     */
    public function reminderPosition(): int
    {
        return max(1, (int) ($this->reminder_position
            ?? config('clinic.defaults.reminder_position', 1)));
    }

    /**
     * Minutes before the visit after which Cancel from the WhatsApp reminder
     * is refused. 0 means it is allowed until the visit starts.
     */
    public function whatsAppCancelCutoffMinutes(): int
    {
        return max(0, (int) ($this->whatsapp_cancel_cutoff_minutes
            ?? config('clinic.defaults.whatsapp_cancel_cutoff_minutes', 60)));
    }

    /**
     * Whether the public booking page is open for this clinic. A deactivated
     * clinic has no public presence at all, so it can never self-book.
     */
    /**
     * Whether WhatsApp messages go to this clinic's patients at all — a super
     * admin's switch, on unless turned off. See WhatsAppMessagingService.
     */
    public function sendsWhatsApp(): bool
    {
        return $this->whatsapp_enabled !== false;
    }

    /**
     * Whether a full day offers its waiting list — a super admin's switch,
     * off until turned on. Off, nobody can join: not on the public page and
     * not through the secretary.
     */
    public function offersWaitingList(): bool
    {
        return $this->is_active && $this->waiting_list_enabled === true;
    }

    /**
     * How many patients one day's waiting list may hold. The column is this
     * clinic's override, the config the default.
     */
    public function waitingListMaxPerDay(): int
    {
        return max(1, (int) ($this->waiting_list_max_per_day
            ?? config('clinic.waiting_list.max_per_day', 10)));
    }

    public function allowsSelfBooking(): bool
    {
        return $this->is_active && $this->self_booking_enabled;
    }

    /**
     * Where a patient goes to book again: the booking page when it is open,
     * otherwise the doctor page, which says how to book. Null for a
     * deactivated clinic, whose public pages are all gone, and for one with
     * no slug, which never had any.
     */
    public function bookAgainUrl(): ?string
    {
        if (! $this->is_active || blank($this->slug)) {
            return null;
        }

        return $this->allowsSelfBooking()
            ? route('patient.book', $this->slug)
            : route('landing', $this->slug);
    }

    /** @return BelongsTo<Specialty, $this> */
    public function specialty(): BelongsTo
    {
        return $this->belongsTo(Specialty::class);
    }

    /** @return HasMany<Doctor, $this> */
    public function doctors(): HasMany
    {
        return $this->hasMany(Doctor::class);
    }

    /**
     * v1 runs one doctor per clinic (SPEC decision #5). This accessor is the
     * single place that assumption lives — multi-doctor changes it here.
     *
     * @return HasOne<Doctor, $this>
     */
    public function doctor(): HasOne
    {
        return $this->hasOne(Doctor::class)->where('is_active', true);
    }

    /** @return BelongsToMany<User, $this> */
    public function staff(): BelongsToMany
    {
        // Through ClinicUser, so a link made from this side still takes the
        // account's owner flag.
        return $this->belongsToMany(User::class)
            ->using(ClinicUser::class)
            ->withPivot('id', 'is_owner')
            ->withTimestamps();
    }

    /**
     * Every branch, active or not, in the doctor's order.
     *
     * @return HasMany<Branch, $this>
     */
    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return HasMany<ClinicPhoto, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(ClinicPhoto::class)->orderBy('sort_order');
    }

    /** @return HasMany<VisitType, $this> */
    public function visitTypes(): HasMany
    {
        return $this->hasMany(VisitType::class)->orderBy('sort_order');
    }

    /** @return HasMany<ClinicSchedule, $this> */
    public function schedules(): HasMany
    {
        return $this->hasMany(ClinicSchedule::class)->orderBy('day_of_week');
    }

    /** @return HasMany<ClinicHoliday, $this> */
    public function holidays(): HasMany
    {
        return $this->hasMany(ClinicHoliday::class)->orderBy('date');
    }

    /** @return HasMany<ClinicExtraDay, $this> */
    public function extraDays(): HasMany
    {
        return $this->hasMany(ClinicExtraDay::class)->orderBy('date');
    }

    /** @return HasMany<ClinicDayChange, $this> */
    public function dayChanges(): HasMany
    {
        return $this->hasMany(ClinicDayChange::class)->orderByDesc('id');
    }

    /** @return HasMany<ClinicOnlineClosedDay, $this> */
    public function onlineClosedDays(): HasMany
    {
        return $this->hasMany(ClinicOnlineClosedDay::class)->orderBy('date');
    }

    /** @return HasMany<ClinicVisitLengthDay, $this> */
    public function visitLengthDays(): HasMany
    {
        return $this->hasMany(ClinicVisitLengthDay::class)->orderBy('date');
    }

    /**
     * How long a visit of this type takes on this clinic date: the date's own
     * length when the clinic has set one, the visit type's otherwise. The
     * slot grid, holds and bookings all ask here, so they always agree.
     */
    public function visitMinutesOn(Carbon|string $date, VisitType $visitType): int
    {
        $day = $date instanceof Carbon ? $date->toDateString() : Carbon::parse($date)->toDateString();

        $minutes = $this->visitLengthDays()->whereDate('date', $day)->value('minutes');

        return $minutes !== null ? (int) $minutes : $visitType->duration_minutes;
    }

    /** @return HasMany<Patient, $this> */
    public function patients(): HasMany
    {
        return $this->hasMany(Patient::class);
    }

    /** @return HasMany<Booking, $this> */
    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    /** @return HasMany<WaitingListEntry, $this> */
    public function waitingListEntries(): HasMany
    {
        return $this->hasMany(WaitingListEntry::class);
    }

    /** @return HasOne<ClinicQrPoster, $this> */
    public function qrPoster(): HasOne
    {
        return $this->hasOne(ClinicQrPoster::class);
    }

    /** @return HasMany<ClinicQrScan, $this> */
    public function qrScans(): HasMany
    {
        return $this->hasMany(ClinicQrScan::class);
    }

    /** @return HasMany<ClinicSlugRedirect, $this> */
    public function slugRedirects(): HasMany
    {
        return $this->hasMany(ClinicSlugRedirect::class);
    }

    /**
     * When the first active branch open on this day opens, or null when
     * none is.
     */
    private function opensOn(Carbon $day): ?Carbon
    {
        $date = Carbon::parse($day->toDateString(), $this->timezone);
        $earliest = null;

        foreach ($this->branches()->active()->get() as $branch) {
            $schedule = $branch->scheduleOn($date);
            $first = $schedule?->is_open ? $schedule->periods->first() : null;

            if ($first === null || $branch->isClosedOn($date)) {
                continue;
            }

            [$opens] = $first->boundsOn($date, $this->timezone);
            $earliest = $earliest === null ? $opens : $earliest->min($opens);
        }

        return $earliest;
    }

    public function scheduleFor(DayOfWeek $day): ?ClinicSchedule
    {
        // The first branch's week. Until booking is per branch (ELA-18) a
        // clinic has that one branch only, so this is the clinic's week;
        // per-branch code asks Branch::scheduleFor() instead.
        return $this->schedules()
            ->where('day_of_week', $day->value)
            ->where('branch_id', $this->firstBranchId())
            ->first();
    }

    /**
     * The branch every clinic was given, where its week and address have
     * always lived.
     */
    /**
     * The first branch's hours on one date — see Branch::scheduleOn(). As
     * scheduleFor(), for code that does not yet ask per branch.
     */
    public function scheduleOn(Carbon|string $date): ?ClinicSchedule
    {
        return $this->firstBranch()?->scheduleOn($date);
    }

    public function firstBranch(): ?Branch
    {
        $id = $this->firstBranchId();

        return $id === null ? null : Branch::query()->find($id);
    }

    /**
     * Asked for on every slot and calendar day, and it never changes: a
     * branch is deactivated, never deleted. Looked up once per model.
     */
    public function firstBranchId(): ?int
    {
        if ($this->firstBranchId === null) {
            $id = $this->branches()->reorder()->min('id');
            $this->firstBranchId = $id === null ? null : (int) $id;
        }

        return $this->firstBranchId;
    }

    /** @var int|null see firstBranchId() */
    private ?int $firstBranchId = null;

    /**
     * The clinic day it is now, at midnight in the clinic's timezone.
     *
     * Usually the calendar date. But while last night's overnight period is
     * still open — 01:30 on a Tuesday, for a Monday that runs 19:00 to 03:00 —
     * it is still Monday: those patients are on Monday's list, and Monday must
     * not be closed out or drop off the queue until its period has ended.
     *
     * Monday also stays current while it still has a patient waiting whose
     * visit is not long over — a delay can push a shift past its own period,
     * and those patients must not vanish from the secretary's list and their
     * tracking pages at midnight. Never past the end of the clinic day.
     */
    public function currentDay(): Carbon
    {
        $now = Carbon::now($this->timezone);
        $today = Carbon::parse($now->toDateString(), $this->timezone);
        $yesterday = Carbon::parse($now->copy()->subDay()->toDateString(), $this->timezone);

        // Last night's evening at whichever active branch the doctor worked
        // it, in one query: the hours never let two branches run past
        // midnight the same night.
        $lastNight = ClinicSchedule::query()
            ->where('clinic_id', $this->id)
            ->where('day_of_week', DayOfWeek::fromDate($yesterday)->value)
            ->where('is_open', true)
            ->whereHas('branch', fn (Builder $query) => $query->where('is_active', true))
            ->with(['periods', 'branch'])
            ->get();

        foreach ($lastNight as $schedule) {
            $overnight = $schedule->overnightPeriod();

            if ($overnight !== null && $now->format('H:i') < $overnight->endTime()) {
                return $schedule->branch->isClosedOn($yesterday) ? $today : $yesterday;
            }
        }

        // Past the end of the clinic day, whatever is still waiting is over.
        if ($now->format('H:i') >= (string) config('clinic.end_of_day.closes_at')) {
            return $today;
        }

        return $this->hasPatientsStillWaiting($yesterday, $now) ? $yesterday : $today;
    }

    /**
     * Whether a day still has someone waiting — booked, in the clinic, or with
     * the doctor — whose visit ended no longer ago than the grace allows.
     * Times are stored as the clinic's wall clock.
     */
    private function hasPatientsStillWaiting(Carbon $day, Carbon $now): bool
    {
        $since = $now->copy()->subMinutes((int) config('clinic.end_of_day.waiting_grace_minutes'));

        return $this->bookings()
            ->whereDate('visit_date', $day->toDateString())
            ->whereIn('status', [BookingStatus::BOOKED, BookingStatus::ARRIVED, BookingStatus::WITH_DOCTOR])
            ->where('end_at', '>=', $since->format('Y-m-d H:i:s'))
            ->exists();
    }

    /**
     * "السبت للخميس" for a run of open days, or the single day's name.
     * Reads the loaded schedules, so eager-load them on a public page.
     */
    public function workingDaysLabel(): ?string
    {
        // The first branch's week, the clinic's own before branches; the
        // public page lists each branch's when there are more (ELA-18).
        $openDays = $this->schedules
            ->where('branch_id', $this->firstBranchId())
            ->where('is_open', true)
            ->sortBy(fn (ClinicSchedule $day): int => $day->day_of_week->value);

        if ($openDays->isEmpty()) {
            return null;
        }

        $first = $openDays->first()->day_of_week;
        $last = $openDays->last()->day_of_week;

        if ($first === $last) {
            return $first->label();
        }

        return __('landing.days_range', [
            'from' => $first->label(),
            // Arabic contracts "لـ" with the article: الخميس becomes للخميس.
            // Keyed on the string, not the locale, so it is a no-op elsewhere.
            'to' => preg_replace('/^ال/u', 'لل', $last->label()),
        ]);
    }

    /**
     * What a map is pointed at: the exact coordinates when the clinic has
     * them, otherwise its written address.
     */
    public function mapQuery(): ?string
    {
        return $this->latitude !== null && $this->longitude !== null
            ? $this->latitude.','.$this->longitude
            : $this->address;
    }

    public function mapLink(): ?string
    {
        $query = $this->mapQuery();

        return $query === null ? null : 'https://maps.google.com/?q='.urlencode($query);
    }

    /** @param Builder<self> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * How many slots a day may take a second booking (Phase 5): the
     * clinic's own number, or the platform default. Zero when it is off.
     */
    public function overbookingCap(): int
    {
        if (! $this->overbooking_enabled) {
            return 0;
        }

        return max(0, $this->overbooking_daily_cap ?? (int) config('clinic.self_booking.reliability.overbooking.daily_cap'));
    }
}
