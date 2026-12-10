<?php

namespace App\Services\V1\Booking;

use App\DTOs\V1\Booking\BookingData;
use App\Enums\ApiErrorCode;
use App\Enums\BookingConfirmVersion;
use App\Enums\BookingSource;
use App\Enums\DayOfWeek;
use App\Enums\OnlineBookingBlockReason;
use App\Enums\OtpChannel;
use App\Exceptions\ApiException;
use App\Exceptions\BookingConfirmVersionChanged;
use App\Models\Booking;
use App\Models\Branch;
use App\Models\Clinic;
use App\Models\Patient;
use App\Models\PhoneVerification;
use App\Models\VisitType;
use App\Models\WaitingListEntry;
use App\Services\Messaging\Otp\OtpChannelResolver;
use App\Services\Settings\SystemSettings;
use App\Services\V1\Messaging\DailyReminderSchedule;
use App\Services\V1\Patients\OnlineBookingService;
use App\Services\V1\Patients\PatientService;
use App\Services\V1\Patients\PhoneVerificationService;
use App\Services\V1\QrPoster\QrScanService;
use App\Services\V1\WaitingList\WaitingListService;
use App\Support\BookingDevice;
use App\Support\NameKey;
use App\Support\PhoneNumber;
use App\Support\VerifiedPhoneSession;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Every rule the public booking page obeys.
 *
 * The page itself is a Livewire component, and **a Livewire component's public
 * properties are whatever the browser last sent** — anyone can post `step: 4`
 * straight to `/livewire/update`. So nothing here trusts the component: the
 * clinic is re-resolved from the URL, the verified phone is read from the
 * session, and every rule that decided what to render is asked again before
 * anything is written.
 *
 * That is the same discipline ClinicComponent already applies for the staff
 * app, on a surface that has no login at all.
 */
class PatientBookingService
{
    public function __construct(
        private readonly BookingDaysService $dayWindow,
        private readonly SlotAvailabilityService $slots,
        private readonly SlotHoldService $holds,
        private readonly BookingService $bookings,
        private readonly PatientService $patients,
        private readonly PhoneVerificationService $verification,
        private readonly VerifiedPhoneSession $verified,
        private readonly SlotGrouper $grouper,
        private readonly QrScanService $qrScans,
        private readonly OnlineBookingService $onlineBooking,
        private readonly WaitingListService $waitingList,
        private readonly SystemSettings $settings,
        private readonly OnlineClosedDayService $onlineClosedDays,
        private readonly DailyReminderSchedule $dailyReminder,
        private readonly OtpChannelResolver $otpChannels,
    ) {}

    /*
    |--------------------------------------------------------------------------
    | Who we are booking with
    |--------------------------------------------------------------------------
    */

    /**
     * The clinic behind a slug, or a 404.
     *
     * A clinic that has not switched self-booking on has no booking page at
     * all — not a disabled one. Same treatment as a deactivated clinic's
     * landing page.
     */
    public function clinicFor(string $slug): Clinic
    {
        $clinic = Clinic::query()
            ->with(['doctor', 'specialty'])
            ->where('slug', $slug)
            ->where('is_active', true)
            ->first();

        if ($clinic === null || ! $clinic->allowsSelfBooking()) {
            abort(404);
        }

        return $clinic;
    }

    /*
    |--------------------------------------------------------------------------
    | What the patient may choose
    |--------------------------------------------------------------------------
    */

    /**
     * The days the page offers — the patient window, which is shorter than the
     * clinic's own so the secretary keeps room for the people who phone her.
     *
     * @return list<array<string, mixed>>
     */
    /**
     * When a day is open for booking, expressed as the doctor's own hours.
     *
     * A count ("15 موعد متاح") tells a patient nothing they can act on — what
     * they want to know is whether the doctor is there in the morning or the
     * evening. A clinic commonly works two separate stretches in a day, so
     * this returns one range per stretch rather than a single span hiding a
     * four-hour gap in the middle.
     *
     * Each range is bounded by the first and last slot actually free inside
     * that stretch, not by the stretch itself: a morning fully booked until
     * noon should read from noon, not from ten.
     *
     * @param  list<Slot>  $free
     * @return list<array{start: Carbon, end: Carbon}>
     */
    private function freeRanges(Clinic $clinic, Carbon $date, array $free, ?Branch $branch = null): array
    {
        if ($free === []) {
            return [];
        }

        $schedule = ($branch ?? $clinic->firstBranch())->scheduleFor(DayOfWeek::fromDate($date));
        $periods = $schedule?->periods ?? collect();

        // No periods on record: one range across everything that is free.
        if ($periods->isEmpty()) {
            return [[
                'start' => $free[0]->startAt,
                'end' => end($free)->endAt,
            ]];
        }

        $ranges = [];

        foreach ($periods as $period) {
            [$opens, $closes] = $period->boundsOn($date, $clinic->timezone);

            $inside = array_values(array_filter(
                $free,
                static fn (Slot $slot): bool => $slot->startAt >= $opens && $slot->startAt < $closes,
            ));

            if ($inside === []) {
                continue;
            }

            $ranges[] = [
                'start' => $inside[0]->startAt,
                'end' => end($inside)->endAt,
            ];
        }

        return $this->merged($ranges);
    }

    /**
     * Folds ranges that touch or overlap into one.
     *
     * Two periods on the same day may overlap — nothing stops a clinic saving
     * 15:00–23:00 and 17:00–23:00 — and the free slots inside the overlap then
     * belong to both, which printed the same times twice. Merging is also the
     * honest reading: one continuous stretch the doctor is available, however
     * many rows the schedule happens to store it in.
     *
     * @param  list<array{start: Carbon, end: Carbon}>  $ranges
     * @return list<array{start: Carbon, end: Carbon}>
     */
    private function merged(array $ranges): array
    {
        usort($ranges, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        $merged = [];

        foreach ($ranges as $range) {
            $last = end($merged);

            if ($last !== false && $range['start'] <= $last['end']) {
                $merged[array_key_last($merged)]['end'] = max($last['end'], $range['end']);

                continue;
            }

            $merged[] = $range;
        }

        return $merged;
    }

    /**
     * The patient's window at this branch, followed by the rest of the week.
     *
     * A day the clinic closed to website bookings reads as closed here — and
     * only here: the secretary's screens still see it open.
     *
     * A doctor who opens two days at a time still wants the patient to see the
     * whole week: a working day past the window is shown, not bookable, with
     * `opens_on` — the day it enters the window, and so the day its booking
     * opens. Without it the page looked like the doctor works two days a week.
     * Only what is shown changes: assertWithinPatientWindow() still refuses
     * any of these days.
     *
     * @return list<array<string, mixed>>
     */
    public function days(Clinic $clinic, ?Branch $branch = null): array
    {
        $window = $clinic->patientBookingWindowDays();
        $shown = max($window, (int) config('clinic.self_booking.days_shown'));
        $days = $this->dayWindow->window($clinic, $shown, $branch);

        if ($days === []) {
            return $days;
        }

        $closed = $this->onlineClosedDays->closedBetween(
            $clinic,
            $days[0]['date']->toDateString(),
            end($days)['date']->toDateString(),
        );

        return array_map(static function (array $day, int $offset) use ($closed, $window): array {
            $isOnlineClosed = $day['is_open'] && $closed->has($day['date']->toDateString());
            $notYetOpen = $day['is_open'] && ! $isOnlineClosed && $offset >= $window;

            return [
                ...$day,
                'is_open' => $day['is_open'] && ! $isOnlineClosed && ! $notYetOpen,
                'is_online_closed' => $isOnlineClosed,
                'opens_on' => $notYetOpen ? $day['date']->copy()->subDays($window - 1) : null,
            ];
        }, $days, array_keys($days));
    }

    /**
     * The branches a patient can book at (ELA-18): active, with working
     * hours, in the doctor's order.
     *
     * @return Collection<int, Branch>
     */
    public function branches(Clinic $clinic): Collection
    {
        // One query, asked once per request by the page (see BookVisit).
        return $clinic->branches()
            ->active()
            ->whereHas('schedules', fn ($query) => $query->where('is_open', true)->whereHas('periods'))
            ->get();
    }

    /**
     * The branch asked for (the page's `?b=`, or the patient's pick) if a
     * patient can book there; otherwise the first that can be. Null only
     * when no branch takes bookings at all.
     *
     * @param  Collection<int, Branch>|null  $branches  this request's branches(), if already read
     */
    public function branchFor(Clinic $clinic, ?int $branchId, ?Collection $branches = null): ?Branch
    {
        $branches ??= $this->branches($clinic);

        return $branches->firstWhere('id', $branchId) ?? $branches->first();
    }

    /**
     * A wa.me link to the clinic, for the things this page deliberately does
     * not do — changing a booking, cancelling one, or anything urgent.
     */
    public function clinicWhatsAppUrl(Clinic $clinic): ?string
    {
        $phone = $clinic->phone === null
            ? null
            : PhoneNumber::tryParse($clinic->phone, $clinic->country_code);

        return $phone === null
            ? null
            : 'https://wa.me/'.ltrim((string) $phone, '+').'?text='.rawurlencode(
                __('landing.whatsapp_greeting', ['clinic' => $clinic->name]),
            );
    }

    /**
     * @return Collection<int, VisitType>
     */
    public function visitTypes(Clinic $clinic): Collection
    {
        return $clinic->visitTypes()->selfBookable()->orderBy('sort_order')->orderBy('id')->get();
    }

    /**
     * What to pre-select.
     *
     * A returning patient is usually booking the same thing again, so their
     * last visit type wins — but only while the clinic still offers it to
     * patients. Otherwise the clinic's "new concern" type, otherwise the first.
     */
    public function defaultVisitType(Clinic $clinic, ?Patient $patient = null): ?VisitType
    {
        $offered = $this->visitTypes($clinic);

        if ($patient !== null) {
            $last = $this->patients->lastVisit($patient)?->visit_type_id;
            $previous = $offered->firstWhere('id', $last);

            if ($previous !== null) {
                return $previous;
            }
        }

        return $offered->firstWhere('is_new_patient_type', true) ?? $offered->first();
    }

    /**
     * The slot grid for one day, or null when there is nothing to draw.
     *
     * `holdToken` is the caller's own claim: everyone else's holds read as
     * taken, theirs does not, or they could not book the slot they are sitting
     * on.
     */
    public function availability(
        Clinic $clinic,
        VisitType $visitType,
        string $date,
        ?string $holdToken = null,
        ?Branch $branch = null,
    ): ?DayAvailability {
        if (! $this->isWithinPatientWindow($clinic, $date)
            || $this->onlineClosedDays->isClosed($clinic, $date)) {
            return null;
        }

        return $this->slots->for(
            $clinic,
            Carbon::parse($date, $clinic->timezone)->startOfDay(),
            $visitType,
            null,
            $holdToken,
            $branch,
        );
    }

    /**
     * A day-by-day summary for the opening screen: how many times are free and
     * when the first one is.
     *
     * Read-only on purpose. Verification takes a minute or two, and
     * availability moves in that time — carrying a slot chosen before it would
     * promise something we cannot keep.
     *
     * @return list<array<string, mixed>>
     */
    public function overview(Clinic $clinic, ?VisitType $visitType = null, ?Branch $branch = null): array
    {
        $visitType ??= $this->defaultVisitType($clinic);

        if ($visitType === null) {
            return [];
        }

        return array_map(function (array $day) use ($clinic, $visitType, $branch): array {
            // days() has already closed the days the clinic shut to the
            // website, so this skips asking again for each one.
            $availability = $day['is_open']
                ? $this->slots->for($clinic, $day['date']->copy()->startOfDay(), $visitType, null, null, $branch)
                : null;

            $free = $availability === null
                ? []
                : array_values(array_filter(
                    $availability->slots,
                    static fn (Slot $slot): bool => $slot->isAvailable,
                ));

            return $day + [
                'available_count' => count($free),
                'first_free' => $free === [] ? null : $free[0]->startAt,
                'free_ranges' => $this->freeRanges($clinic, $day['date'], $free, $branch),
                // A day not open yet has no slots to read, so it shows the
                // doctor's hours at this branch instead — enough to plan around.
                'hours' => ($day['opens_on'] ?? null) !== null
                    ? $this->workingHours($clinic, $day['date'], $branch)
                    : [],
            ];
        }, $this->days($clinic, $branch));
    }

    /**
     * The doctor's hours on a date, one range per stretch she works — her
     * schedule, not what is still free.
     *
     * @return list<array{start: Carbon, end: Carbon}>
     */
    private function workingHours(Clinic $clinic, Carbon $date, ?Branch $branch = null): array
    {
        // ELA-18: the branch's own week, like freeRanges().
        $schedule = ($branch ?? $clinic->firstBranch())->scheduleFor(DayOfWeek::fromDate($date));
        $periods = $schedule?->periods ?? collect();

        return $periods
            ->map(static function ($period) use ($clinic, $date): array {
                [$opens, $closes] = $period->boundsOn($date, $clinic->timezone);

                return ['start' => $opens, 'end' => $closes];
            })
            ->sortBy(static fn (array $range) => $range['start'])
            ->values()
            ->all();
    }

    /*
    |--------------------------------------------------------------------------
    | Proving the phone
    |--------------------------------------------------------------------------
    */

    /**
     * A code for this number — the one already on its way when it still works.
     *
     * @return bool whether a new code was sent; false means the live one was
     *              handed back
     */
    public function requestCode(Clinic $clinic, string $phone, ?string $ip = null, ?OtpChannel $via = null): bool
    {
        $this->assertOpen($clinic);

        // Only a channel the admin has on, and not down by the alarm: a
        // hand-edited choice falls back to the usual one.
        $via = $via === null ? null : $this->otpChannels->choose($via);

        return $this->verification->requestOrReuse($clinic, $phone, $ip, $via)->wasRecentlyCreated;
    }

    /**
     * The channels the patient may pick from before the code is sent, the
     * usual one first. One entry means there is nothing to pick.
     *
     * @return list<OtpChannel>
     */
    public function otpChoices(): array
    {
        return $this->otpChannels->choices();
    }

    /**
     * Always a new code: the way out of a message that never arrived.
     *
     * `$via` is the "send it by SMS / on WhatsApp instead" link. Honoured only
     * when {@see otherOtpChannel()} offers that channel. Without it, the new
     * code goes on the current code's channel while that is still allowed,
     * otherwise on the normal one. The new code
     * retires the old one either way: only the newest is checked.
     */
    public function resendCode(Clinic $clinic, string $phone, ?string $ip = null, ?OtpChannel $via = null): void
    {
        $this->assertOpen($clinic);

        if ($via !== null && $via !== $this->otherOtpChannel($clinic, $phone)) {
            $via = null;
        }

        // A plain "send a new code" stays on the channel the current code
        // went on: the one the patient picked, or the one it fell back to.
        // The admin's channel instead would send a patient who picked SMS a
        // WhatsApp code they cannot receive, or resend on the channel that
        // just failed. Only while that channel is still allowed.
        if ($via === null) {
            $current = $this->currentCode($clinic, $phone)?->channel;
            $via = $current !== null && in_array($current, $this->otpChannels->choices(), true) ? $current : null;
        }

        $this->verification->request($clinic, $phone, $ip, $via);
    }

    /** The newest code sent to this number, for the code screen. */
    public function currentCode(Clinic $clinic, string $phone): ?PhoneVerification
    {
        try {
            return $this->verification->current($clinic, $phone);
        } catch (ApiException) {
            return null;
        }
    }

    /**
     * The channel the patient may switch to for a new code, or null: both
     * channels must be on, and the other one not down by the alarm. The same
     * rule as the choice before the first code, so a patient never has to go
     * back a step to reach a channel this link would not offer.
     *
     * None after a fallback: the other channel is the one that just failed,
     * and asking it again would fail again, fall back again, and replace the
     * code the patient may be reading.
     */
    public function otherOtpChannel(Clinic $clinic, string $phone): ?OtpChannel
    {
        $current = $this->currentCode($clinic, $phone);

        if ($current?->fell_back) {
            return null;
        }

        $other = ($current?->channel ?? $this->otpChannels->channel())->other();

        return in_array($other, $this->otpChannels->choices(), true) ? $other : null;
    }

    /**
     * What the patient should be told the code arrives by: the channel the
     * next code actually goes on. That is the one the admin set on the
     * system settings page, or WhatsApp while the alarm says SMS is down.
     *
     * Not read from CLINIC_OTP_DRIVER. That only picks the SMS provider
     * (`zadx`, or `log` while testing); any other value, `cloud_api`
     * included, sends through the log driver on the SMS path, so naming
     * WhatsApp for it promised a channel the code never used.
     */
    public function otpChannel(): string
    {
        return $this->otpChannels->channel()->label();
    }

    /**
     * The first day in the window the patient can do something on: a free
     * slot to book, or a full day whose waiting list they can still join.
     * Today if there is none.
     *
     * Landing on today regardless meant a patient whose clinic was already
     * booked out arrived on a dead day — selected, empty, and with no hint
     * that the next day was fine. The strip is there to be scanned, not
     * corrected.
     *
     * A full day with its list open is not dead, though: skipping it took a
     * patient who rang for today straight to tomorrow, past the list kept for
     * exactly them. The page offers the next day with room beside the list.
     * A day already over, or whose list is at its cap, is still skipped.
     *
     * @param  list<array<string, mixed>>|null  $days  an overview already built
     *                                                 for this clinic and visit
     *                                                 type, to save building it
     *                                                 twice in one request
     */
    public function firstBookableDate(Clinic $clinic, ?VisitType $visitType = null, ?array $days = null, ?Branch $branch = null): string
    {
        foreach ($days ?? $this->overview($clinic, $visitType, $branch) as $day) {
            if (! $day['is_open']) {
                continue;
            }

            $date = $day['date']->toDateString();

            if (($day['available_count'] ?? 0) > 0 || $this->canWaitOn($clinic, $date, $branch)) {
                return $date;
            }
        }

        return $clinic->currentDay()->toDateString();
    }

    /**
     * The first day after `$date` in the window with a free slot — offered on
     * a full day, beside its waiting list.
     *
     * @param  list<array<string, mixed>>  $days  the overview the page shows
     */
    public function nextFreeDay(array $days, string $date): ?array
    {
        foreach ($days as $day) {
            if ($day['date']->toDateString() > $date && ($day['available_count'] ?? 0) > 0) {
                return $day;
            }
        }

        return null;
    }

    /** A full day a patient could still wait on: list on, day not over, room left. */
    private function canWaitOn(Clinic $clinic, string $date, ?Branch $branch = null): bool
    {
        $branch ??= $clinic->firstBranch();

        return $branch->offersWaitingList()
            && $this->waitingList->isJoinable($clinic, $date, $branch)
            && ! $this->waitingList->isFull($clinic, $date, $branch);
    }

    /**
     * The day's slots as a few collapsed stretches, or none when it is short.
     *
     * A view concern and nothing more: the slots handed back are the same
     * objects the availability service produced, and an empty result means
     * "render the flat list", not "no slots".
     *
     * @return list<SlotGroup>
     */
    public function slotGroups(Clinic $clinic, DayAvailability $availability, ?Branch $branch = null): array
    {
        $date = $availability->date;
        $schedule = ($branch ?? $clinic->firstBranch())->scheduleFor(DayOfWeek::fromDate($date));

        $periods = [];

        foreach ($schedule?->periods ?? [] as $period) {
            $periods[] = $period->boundsOn($date, $clinic->timezone);
        }

        return $this->grouper->group($availability->slots, $periods);
    }

    /**
     * Whether a patient booking with this clinic has to prove the number.
     *
     * The project's switch first — off is off everywhere, pulled when the SMS
     * provider is down — then the clinic's own (SystemSettings, Clinic).
     */
    public function requiresOtp(Clinic $clinic): bool
    {
        return $this->settings->requireOtp() && $clinic->otp_required;
    }

    /**
     * Takes the number on trust, when verification is switched off.
     *
     * Deliberately routed through the same session the verified flow uses, so
     * nothing downstream has to know the difference: the duplicate-booking
     * check, the returning-patient lookup and the write all keep reading one
     * place for "whose booking is this".
     *
     * Named for what it is. The number here has *not* been verified — it has
     * been parsed, normalised and believed. Nothing should read it as proof.
     */
    public function acceptPhoneUnverified(Clinic $clinic, string $phone): string
    {
        $this->assertOpen($clinic);

        if ($this->requiresOtp($clinic)) {
            throw new \LogicException(
                'Refusing to skip phone verification while it is switched on.',
            );
        }

        $e164 = $this->verification->normalise($clinic, $phone);

        $this->verified->remember($clinic, $e164, proved: false);

        return $e164;
    }

    /**
     * Checks the code and, on success, remembers the number for this browser.
     *
     * The session is what every later step is gated on — never the component's
     * own idea of which step it is on.
     */
    public function verifyCode(Clinic $clinic, string $phone, string $code): string
    {
        $this->assertOpen($clinic);

        $verification = $this->verification->verify($clinic, $phone, $code);

        $this->verified->remember($clinic, $verification->phone);

        return $verification->phone;
    }

    /**
     * The number this browser proved it owns, or null. While this clinic asks
     * for a code, a number taken on trust when OTP was off does not count.
     */
    public function verifiedPhone(Clinic $clinic): ?string
    {
        return $this->verified->phoneFor($clinic, proofRequired: $this->requiresOtp($clinic));
    }

    /**
     * Drops the proof — the patient wants to book for a different number.
     * Typing another one is a different claim and has to be proved on its own.
     */
    public function forgetVerification(Clinic $clinic): void
    {
        $this->verified->forget($clinic);
    }

    /**
     * The patient behind the verified number, if the clinic already knows
     * them: the one chosen on this proof, or the only one on the number.
     * Null for somebody new, and while several share the number and none
     * has been chosen (whoChooses() says when to ask).
     */
    public function verifiedPatient(Clinic $clinic): ?Patient
    {
        $onPhone = $this->patientsOnVerifiedPhone($clinic);
        $chosen = $this->verified->chosen($clinic);

        return match (true) {
            $chosen === 'new' => null,
            is_int($chosen) => $onPhone->firstWhere('id', $chosen),
            default => $onPhone->count() === 1 ? $onPhone->first() : null,
        };
    }

    /**
     * Everyone on file at the verified number, oldest first. Already E.164:
     * PhoneVerificationService normalises before it sends, and that is the
     * string the session holds.
     *
     * @return Collection<int, Patient>
     */
    public function patientsOnVerifiedPhone(Clinic $clinic): Collection
    {
        $phone = $this->verifiedPhone($clinic);

        return $phone === null ? collect() : $this->patients->atPhone($clinic, $phone);
    }

    /**
     * Whether the page must ask who is booking. Settles it without asking
     * when the typed name is one on the number (normalised, so «عزة» finds
     * «عزه»), or when nobody is on file yet.
     */
    public function whoChooses(Clinic $clinic, string $typedName): bool
    {
        if ($this->verifiedPhone($clinic) === null) {
            return false;
        }

        $chosen = $this->verified->chosen($clinic);

        // One patient per number at this clinic: the number's patient books,
        // as before shared numbers, whatever name is typed. A number that
        // already holds several (the switch was on once) is still asked
        // which of them, never guessed, and offered nobody new.
        if (! $clinic->shared_phones_enabled) {
            $onPhone = $this->patientsOnVerifiedPhone($clinic);

            if ($onPhone->count() < 2) {
                $only = $onPhone->first();

                if ($only !== null && (string) $chosen !== (string) $only->id) {
                    $this->verified->choose($clinic, $only->id);
                }

                return false;
            }

            if ($chosen === 'new') {
                $this->verified->unchoose($clinic);
                $chosen = null;
            }
        }

        // "Somebody new" under a name already on the number is that patient:
        // the booking would land on their file anyway (createAtPhone), so
        // their ban, pause and upcoming visit apply. The name is the page's
        // own field and can change after the choice, so this is asked again
        // on every render.
        if ($chosen === 'new') {
            $named = $this->namedOnPhone($clinic, $typedName);

            if ($named !== null) {
                $this->verified->choose($clinic, $named->id);
            }

            return false;
        }

        if ($chosen !== null) {
            return false;
        }

        $onPhone = $this->patientsOnVerifiedPhone($clinic);

        if ($onPhone->isEmpty()) {
            return false;
        }

        $named = $this->namedOnPhone($clinic, $typedName);

        if ($named !== null) {
            $this->verified->choose($clinic, $named->id);

            return false;
        }

        return true;
    }

    /**
     * Who on the verified number is booking: one of the patients on it, or
     * null for somebody new — refused when the number has no room left.
     * The id is checked against the number, never taken on trust.
     */
    public function choosePatient(Clinic $clinic, ?int $patientId): void
    {
        $this->assertVerified($clinic);
        $onPhone = $this->patientsOnVerifiedPhone($clinic);

        if ($patientId === null) {
            if ($onPhone->count() >= $this->patients->perPhoneCap($clinic)) {
                throw ApiException::make(
                    ApiErrorCode::PHONE_FULL,
                    __('patient.phone_full', ['count' => $this->patients->perPhoneCap($clinic)]),
                    http: 422,
                );
            }

            $this->verified->choose($clinic, 'new');

            return;
        }

        if ($onPhone->firstWhere('id', $patientId) === null) {
            throw ApiException::make(ApiErrorCode::PATIENT_NOT_FOUND, __('patient.not_found'), http: 404);
        }

        $this->verified->choose($clinic, $patientId);
    }

    /** Whether this number has room for one more patient. */
    public function phoneHasRoom(Clinic $clinic): bool
    {
        return $this->patientsOnVerifiedPhone($clinic)->count() < $this->patients->perPhoneCap($clinic);
    }

    /**
     * Who a booking or a waiting-list place is for: the verified patient, or
     * null for somebody new. A request that skipped the "who is booking"
     * screen on a shared number is refused rather than guessed.
     */
    private function bookingPatient(Clinic $clinic): ?Patient
    {
        $patient = $this->verifiedPatient($clinic);

        if ($patient !== null || $this->verified->chosen($clinic) === 'new' || $this->patientsOnVerifiedPhone($clinic)->isEmpty()) {
            return $patient;
        }

        throw ApiException::make(ApiErrorCode::PATIENT_NOT_CHOSEN, __('patient.not_chosen'), http: 409);
    }

    /**
     * The file a booking under this name really lands on. "Somebody new" whose
     * name is already on the number is that patient (createAtPhone hands back
     * the file it matches), so the guards ask about them, not about nobody.
     */
    private function bookingTarget(Clinic $clinic, string $name): ?Patient
    {
        return $this->bookingPatient($clinic) ?? $this->namedOnPhone($clinic, $name);
    }

    /** The patient on the verified number with this name (normalised), if any. */
    private function namedOnPhone(Clinic $clinic, string $name): ?Patient
    {
        if (trim($name) === '') {
            return null;
        }

        return $this->patientsOnVerifiedPhone($clinic)
            ->first(fn (Patient $patient): bool => NameKey::same($patient->name, $name));
    }

    /**
     * Refuses a booking or a waiting-list place for a patient who is held
     * back, or who already has a visit to come. Asked about the file the
     * request lands on, whatever the page showed.
     */
    private function assertMayBook(Clinic $clinic, ?Patient $patient): void
    {
        if ($patient === null) {
            return;
        }

        if ($this->onlineBooking->isHeldBack($patient)) {
            throw ApiException::make(
                ApiErrorCode::ONLINE_BOOKING_BLOCKED,
                $this->blockedMessageFor($patient),
                http: 403,
            );
        }

        if ($this->patients->upcomingBooking($clinic, $patient) !== null) {
            throw ApiException::make(
                ApiErrorCode::BOOKING_NOT_EDITABLE,
                __('booking.self_booking.already_booked'),
                http: 409,
            );
        }
    }

    /**
     * A visit this patient is already waiting on.
     *
     * Booking a second one while the first is still to come is almost always a
     * mistake, so the page stops and shows them the one they have. Cancelled,
     * no-show, completed and past visits do not block anything.
     */
    public function upcomingBooking(Clinic $clinic): ?Booking
    {
        $patient = $this->verifiedPatient($clinic);

        if ($patient === null) {
            return null;
        }

        return $this->patients->upcomingBooking($clinic, $patient);
    }

    /**
     * Whether the patient behind the verified number may not book here —
     * banned by the reliability rules or by the clinic, or inside a short
     * pause after a late cancel or a no-show. Asked only once the number is
     * proved, so typing somebody's number reveals nothing.
     */
    public function isBlocked(Clinic $clinic): bool
    {
        $patient = $this->verifiedPatient($clinic);

        return $patient !== null && $this->onlineBooking->isHeldBack($patient);
    }

    /**
     * What a blocked patient is told. A ban by the rules names its reason; a
     * block by hand and a pause are not explained (a pause is silent: nothing
     * to argue with, and no reason to try another number). Every screen
     * offers the clinic's phone.
     */
    public function blockedMessage(Clinic $clinic): string
    {
        $patient = $this->verifiedPatient($clinic);

        return $patient === null
            ? __('booking.self_booking.blocked_lead_manual')
            : $this->blockedMessageFor($patient);
    }

    private function blockedMessageFor(Patient $patient): string
    {
        if (! $this->onlineBooking->isBlocked($patient)) {
            return __('booking.self_booking.blocked_lead_manual');
        }

        return match ($this->onlineBooking->blockReason($patient)) {
            OnlineBookingBlockReason::NO_SHOWS => __('booking.self_booking.blocked_lead'),
            OnlineBookingBlockReason::POINTS => __('booking.self_booking.blocked_lead_points'),
            default => __('booking.self_booking.blocked_lead_manual'),
        };
    }

    /*
    |--------------------------------------------------------------------------
    | Holding and booking
    |--------------------------------------------------------------------------
    */

    /**
     * Claims a slot while the patient finishes. Moves the claim when they pick
     * a different time rather than leaving a second one behind.
     */
    public function holdSlot(
        Clinic $clinic,
        int $visitTypeId,
        string $date,
        string $startTime,
        ?string $token = null,
        ?Branch $branch = null,
    ): string {
        $this->assertOpen($clinic);
        $this->assertVerified($clinic);
        $this->assertNotBlocked($clinic);
        $this->assertWithinPatientWindow($clinic, $date);
        $this->onlineClosedDays->assertOpen($clinic, $date);

        return $this->holds->hold(
            $clinic,
            $visitTypeId,
            $date,
            $startTime,
            BookingSource::PATIENT_WEB,
            null,
            $token,
            $this->assertBookableBranch($clinic, $branch),
        )->token;
    }

    public function releaseSlot(?string $token): void
    {
        $this->holds->release($token);
    }

    /**
     * Which popup to show before booking this slot, as of now.
     *
     * Version A while the visit-day reminder is still to come for it: the
     * patient confirms or cancels from that. Version B when it will not — it
     * has already gone out today, or this booking would not get one.
     */
    public function confirmVersion(Clinic $clinic, string $date, string $startTime, ?Branch $branch = null): BookingConfirmVersion
    {
        $startAt = $this->slots->startAt($clinic, $date, $startTime, $branch);

        return $this->dailyReminder->willRemind($clinic, $date, $startAt, $this->verifiedPatient($clinic))
            ? BookingConfirmVersion::REMINDER_AHEAD
            : BookingConfirmVersion::CONFIRMS_NOW;
    }

    /**
     * Writes the booking.
     *
     * Every rule that decided what to render is asked again here, because the
     * render happened on data the browser could since have changed.
     *
     * So is the popup's version: `$shown` is the one the patient tapped. If
     * it no longer applies, nothing is booked and BookingConfirmVersionChanged
     * says which one does, so the page can show it. The popup is wording
     * only: either version books the same ordinary booking.
     */
    public function confirm(
        Clinic $clinic,
        string $name,
        int $visitTypeId,
        string $date,
        string $startTime,
        ?string $holdToken = null,
        ?Branch $branch = null,
        ?BookingConfirmVersion $shown = null,
    ): Booking {
        $this->assertOpen($clinic);
        $branch = $this->assertBookableBranch($clinic, $branch);
        $phone = $this->assertVerified($clinic);
        $this->assertNotBlocked($clinic);
        $this->assertWithinPatientWindow($clinic, $date);
        $this->onlineClosedDays->assertOpen($clinic, $date);
        $this->assertSelfBookable($clinic, $visitTypeId);

        // The verified number and the choice made on it are the identity; a
        // name only creates a patient the clinic does not know yet, or names
        // one already on the number (bookingTarget).
        $patient = $this->bookingTarget($clinic, $name);
        $this->assertMayBook($clinic, $patient);

        $version = $this->confirmVersion($clinic, $date, $startTime, $branch);

        if ($shown !== null && $shown !== $version) {
            throw new BookingConfirmVersionChanged($version);
        }

        $booking = $this->bookings->create(
            $clinic,
            new BookingData(
                patientId: $patient?->id,
                patientName: trim($name),
                phone: $phone,
                age: null,
                // They asked us to send them a code and typed it back; that is
                // consent to be messaged about this visit.
                whatsappOptIn: true,
                visitTypeId: $visitTypeId,
                date: $date,
                startTime: $startTime,
                source: BookingSource::PATIENT_WEB,
                holdToken: $holdToken,
                // Read from this browser's session, never from the page.
                referral: $this->qrScans->referralFor($clinic),
                newPatient: $patient === null,
                deviceKey: $clinic->device_detection_enabled ? app(BookingDevice::class)->key() : null,
            ),
            // No account behind a public page.
            actor: null,
            branch: $branch,
        );

        if ($patient !== null) {
            // They asked us to send them a code and typed it back; that is
            // consent to be messaged about this visit. Only once it is booked:
            // a refused booking consents to nothing.
            $this->patients->grantWhatsAppConsent($patient);
        }

        return $booking;
    }

    /**
     * A branch the page may book at; the page's choice is asked again here
     * because the browser could have changed it.
     */
    private function assertBookableBranch(Clinic $clinic, ?Branch $branch): Branch
    {
        $bookable = $branch === null
            ? $this->branchFor($clinic, null)
            : $this->branches($clinic)->firstWhere('id', $branch->id);

        if ($bookable === null) {
            throw ApiException::make(
                ApiErrorCode::CLINIC_CLOSED_THAT_DAY,
                ClosedReason::BRANCH_INACTIVE->label(),
                details: ['reason' => ClosedReason::BRANCH_INACTIVE->value],
                http: 409,
            );
        }

        return $bookable;
    }

    /*
    |--------------------------------------------------------------------------
    | The waiting list
    |--------------------------------------------------------------------------
    */

    /**
     * What the page offers on a full day: whether the list can be joined,
     * whether it has room, and this patient's place on it if they have one.
     * Null when there is nothing to offer — the clinic has no list, or the
     * day cannot take one.
     *
     * @return array{full: bool, entry: WaitingListEntry|null}|null
     */
    public function waitingListOffer(Clinic $clinic, string $date, ?Branch $branch = null): ?array
    {
        // The list of the branch they are booking at; none where that branch
        // keeps none (ELA-21).
        $branch ??= $clinic->firstBranch();

        if (! $branch->offersWaitingList()
            || ! $this->isWithinPatientWindow($clinic, $date)
            || $this->onlineClosedDays->isClosed($clinic, $date)
            || ! $this->waitingList->isJoinable($clinic, $date, $branch)) {
            return null;
        }

        $patient = $this->verifiedPatient($clinic);

        return [
            'full' => $this->waitingList->isFull($clinic, $date, $branch),
            'entry' => $patient === null ? null : $this->waitingList->entryFor($clinic, $patient, $date, $branch),
            // Said on the page, before they tap — rather than a refusal after.
            'left_too_often' => $patient !== null && $this->waitingList->hasLeftTooOften($clinic, $patient, $date, $branch),
        ];
    }

    /**
     * Puts the verified patient on a full day's list.
     *
     * The same guards as a booking, asked again, plus one of its own: the day
     * must really be full for this visit type. A list for a day with a free
     * slot would only keep somebody waiting for what they could book now.
     */
    public function joinWaitingList(Clinic $clinic, string $name, int $visitTypeId, string $date, ?Branch $branch = null): WaitingListEntry
    {
        $this->assertOpen($clinic);
        $branch = $this->assertBookableBranch($clinic, $branch);
        $phone = $this->assertVerified($clinic);
        $this->assertNotBlocked($clinic);
        $this->assertWithinPatientWindow($clinic, $date);
        $this->onlineClosedDays->assertOpen($clinic, $date);
        $visitType = $this->assertSelfBookable($clinic, $visitTypeId);

        // As in confirm(): held back, or one visit still to come, refuses the
        // list too — asked about the file the place would land on.
        $target = $this->bookingTarget($clinic, $name);
        $this->assertMayBook($clinic, $target);

        $availability = $this->availability($clinic, $visitType, $date, branch: $branch);

        if ($availability !== null && $availability->hasAvailableSlot()) {
            throw ApiException::make(
                ApiErrorCode::WAITING_LIST_DAY_NOT_FULL,
                __('waiting_list.day_not_full'),
                http: 409,
            );
        }

        // As in confirm(): the verified number and the choice made on it are
        // the identity, and a name only ever creates a patient the clinic
        // does not know yet.
        $patient = $target
            ?? $this->patients->createAtPhone($clinic, trim($name), $this->patients->parsePhone($clinic, $phone));

        return $this->waitingList->join($clinic, $patient, $visitType, $date, BookingSource::PATIENT_WEB, branch: $branch);
    }

    /**
     * The verified patient's own entry, still on the list — or null, so a
     * tampered id shows nothing rather than somebody else's place.
     */
    public function waitingEntry(Clinic $clinic, ?int $entryId): ?WaitingListEntry
    {
        $patient = $this->verifiedPatient($clinic);

        if ($entryId === null || $patient === null) {
            return null;
        }

        return $clinic->waitingListEntries()
            ->with(['patient', 'visitType'])
            ->waiting()
            ->where('patient_id', $patient->id)
            ->whereKey($entryId)
            ->first();
    }

    public function leaveWaitingList(Clinic $clinic, int $entryId): void
    {
        $entry = $this->waitingEntry($clinic, $entryId);

        if ($entry !== null) {
            $this->waitingList->leave($entry);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The guards
    |--------------------------------------------------------------------------
    */

    public function isWithinPatientWindow(Clinic $clinic, string $date): bool
    {
        $today = $clinic->currentDay();
        $last = $today->copy()->addDays($clinic->patientBookingWindowDays() - 1);
        $day = Carbon::parse($date, $clinic->timezone)->startOfDay()->toDateString();

        return $day >= $today->toDateString() && $day <= $last->toDateString();
    }

    private function assertOpen(Clinic $clinic): void
    {
        if (! $clinic->allowsSelfBooking()) {
            throw ApiException::make(
                ApiErrorCode::SELF_BOOKING_DISABLED,
                __('booking.self_booking.disabled'),
                http: 403,
            );
        }
    }

    private function assertVerified(Clinic $clinic): string
    {
        $phone = $this->verifiedPhone($clinic);

        if ($phone === null) {
            throw ApiException::make(
                ApiErrorCode::PHONE_NOT_VERIFIED,
                __('patient.otp.not_verified'),
                http: 403,
            );
        }

        return $phone;
    }

    /**
     * The page shows a blocked patient their own screen; this is what a
     * request that skips it gets.
     */
    private function assertNotBlocked(Clinic $clinic): void
    {
        if ($this->isBlocked($clinic)) {
            throw ApiException::make(
                ApiErrorCode::ONLINE_BOOKING_BLOCKED,
                $this->blockedMessage($clinic),
                http: 403,
            );
        }
    }

    /**
     * The patient window is narrower than the clinic's, and
     * SlotAvailabilityService only knows the clinic's — so it would happily
     * offer day 6 of 7. This is the only thing standing between a crafted
     * request and a booking three weeks out.
     */
    private function assertWithinPatientWindow(Clinic $clinic, string $date): void
    {
        if (! $this->isWithinPatientWindow($clinic, $date)) {
            throw ApiException::make(
                ApiErrorCode::SLOT_OUTSIDE_WINDOW,
                __('booking.self_booking.outside_window', [
                    'days' => $clinic->patientBookingWindowDays(),
                ]),
                http: 409,
            );
        }
    }

    private function assertSelfBookable(Clinic $clinic, int $visitTypeId): VisitType
    {
        $visitType = $clinic->visitTypes()->selfBookable()->whereKey($visitTypeId)->first();

        if ($visitType === null) {
            throw ApiException::make(
                ApiErrorCode::VISIT_TYPE_INACTIVE,
                __('booking.visit_type_inactive'),
            );
        }

        return $visitType;
    }
}
