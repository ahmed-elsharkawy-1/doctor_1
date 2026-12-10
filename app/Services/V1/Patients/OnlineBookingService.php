<?php

namespace App\Services\V1\Patients;

use App\Enums\BookingOutcome;
use App\Enums\BookingSource;
use App\Enums\BookingStatus;
use App\Enums\OnlineBookingBlockReason;
use App\Enums\PatientClass;
use App\Models\Clinic;
use App\Models\Patient;
use App\Services\V1\Reliability\BookingOutcomes;
use App\Services\V1\Reliability\Outcome;
use App\Services\V1\Reliability\PatientClassifier;
use App\Services\V1\Reliability\PatientLinks;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Whether a patient may book on the public page: the reliability rules.
 *
 * At a clinic with the rules on (`clinics.no_show_block_enabled`):
 *  - **Pause.** A late cancel closes the page to her for 48 hours, a no-show
 *    for 72, a third early cancel inside 14 days for 48 (not for a very
 *    committed patient). Nothing is stored;
 *    it is read from her bookings, and it ends on its own.
 *  - **Ban.** A no-show is 2 points, a late cancel 1, an early cancel 0. At
 *    4 points inside the last 60 days she is blocked (two no-shows still
 *    block, as the old rule did). The block is stored, and stays until the
 *    clinic lifts it or she comes to 2 visits in a row booked by the clinic.
 *
 * Numbers in `clinic.self_booking.reliability`. What counts as a late cancel,
 * and what does not count at all, is BookingOutcomes'.
 *
 * The clinic can lift a block (only what happens after that counts again,
 * for pauses too) or block by hand, which works whether the rules are on or
 * not. Only the public page reads any of this: the clinic books anybody by
 * phone exactly as before.
 */
class OnlineBookingService
{
    public function __construct(
        private readonly BookingOutcomes $outcomes,
        private readonly PatientClassifier $classifier,
        private readonly PatientLinks $links,
    ) {}

    /**
     * The stored ban, by the rules or by the clinic's hand — on her file or
     * on any file linked to it: one person, however many numbers.
     */
    public function isBlocked(Patient $patient): bool
    {
        return $this->blockedFile($patient) !== null;
    }

    /** Why she is blocked, from whichever of her files holds the ban. */
    public function blockReason(Patient $patient): ?OnlineBookingBlockReason
    {
        return $this->blockedFile($patient)?->online_booking_block_reason;
    }

    /** The file holding her ban: her own first, then a linked one. */
    public function blockedFile(Patient $patient): ?Patient
    {
        if ($patient->online_booking_blocked_at !== null) {
            return $patient;
        }

        return $this->linkedFiles($patient)->first(fn (Patient $file): bool => $file->online_booking_blocked_at !== null);
    }

    /** Banned, or inside a pause: the public page is closed to her. */
    public function isHeldBack(Patient $patient): bool
    {
        return $this->isBlocked($patient) || $this->pausedUntil($patient) !== null;
    }

    /**
     * When her current pause ends, or null when she is not paused. Clinic
     * time.
     */
    public function pausedUntil(Patient $patient): ?Carbon
    {
        if (! $patient->clinic->no_show_block_enabled) {
            return null;
        }

        $counted = $this->counted($patient);
        $hours = config('clinic.self_booking.reliability.cooldown_hours');
        $until = null;

        foreach ($counted as $outcome) {
            $end = match ($outcome->outcome) {
                BookingOutcome::LATE_CANCEL => $outcome->at->copy()->addHours((int) $hours['late_cancel']),
                BookingOutcome::NO_SHOW => $outcome->at->copy()->addHours((int) $hours['no_show']),
                default => null,
            };

            if ($end !== null && ($until === null || $end->gt($until))) {
                $until = $end;
            }
        }

        $repeat = $this->repeatEarlyCancelEnd($counted, (int) $hours['repeat_early_cancel']);

        // A very committed patient cancelling early, however often, is
        // planning ahead, not hoarding slots.
        if ($repeat !== null && $this->classifier->for($patient)->class === PatientClass::VERY_COMMITTED) {
            $repeat = null;
        }

        if ($repeat !== null && ($until === null || $repeat->gt($until))) {
            $until = $repeat;
        }

        return $until !== null && $until->gt($this->now($patient)) ? $until : null;
    }

    /**
     * Her points inside the ban window, counted after the clinic last lifted
     * a block.
     */
    public function points(Patient $patient): int
    {
        return $this->inBanWindow($patient)->sum(fn (Outcome $outcome): int => $outcome->outcome->points());
    }

    /**
     * The no-shows inside the ban window. Two of them alone reach the ban;
     * kept for the API's `counted_no_shows`.
     */
    public function countedNoShows(Patient $patient): int
    {
        return $this->inBanWindow($patient)
            ->filter(fn (Outcome $outcome): bool => $outcome->outcome === BookingOutcome::NO_SHOW)
            ->count();
    }

    /** The most recent no-show, counted or not — for the clinic's eyes. */
    public function lastNoShowDate(Patient $patient): ?Carbon
    {
        $date = $patient->bookings()
            ->where('status', BookingStatus::NO_SHOW)
            ->max('visit_date');

        return $date === null ? null : Carbon::parse($date);
    }

    /**
     * Run after anything that changes her record: a no-show, her cancel, a
     * finished visit. Blocks her on reaching the points, or lifts a block
     * the rules set once she has earned it back. Returns true when it
     * blocked her.
     */
    public function review(Patient $patient): bool
    {
        $blocked = $this->blockedFile($patient);

        if ($blocked !== null) {
            if ($blocked->online_booking_block_reason !== OnlineBookingBlockReason::MANUAL && $this->earnedLift($patient, $blocked)) {
                $this->liftRulesBans($patient);
            }

            return false;
        }

        if (! $patient->clinic->no_show_block_enabled || $this->points($patient) < $this->banPoints()) {
            return false;
        }

        $this->stamp($patient, OnlineBookingBlockReason::POINTS);

        return true;
    }

    /**
     * The same review for several patients of one clinic at once — the day
     * closing on its own marks them in bulk. Returns how many it blocked.
     *
     * @param  iterable<int>  $patientIds
     */
    public function checkPatients(Clinic $clinic, iterable $patientIds): int
    {
        return $clinic->patients()
            ->whereIn('id', collect($patientIds)->unique()->values())
            ->get()
            ->filter(fn (Patient $patient) => $this->review($patient->setRelation('clinic', $clinic)))
            ->count();
    }

    /**
     * Patients of this clinic the rules would block today and have not yet.
     *
     * @return Collection<int, Patient>
     */
    public function qualifying(Clinic $clinic): Collection
    {
        $since = $clinic->currentDay()->subDays($this->banWindowDays())->toDateString();

        // Only someone with a no-show or a cancel in the window can have points.
        $ids = $clinic->bookings()
            ->whereIn('status', [BookingStatus::NO_SHOW, BookingStatus::CANCELLED])
            ->whereDate('visit_date', '>=', $since)
            ->whereNotNull('patient_id')
            ->distinct()
            ->pluck('patient_id');

        return $clinic->patients()
            ->whereIn('id', $ids)
            ->whereNull('online_booking_blocked_at')
            ->orderBy('id')
            ->get()
            ->each(fn (Patient $patient) => $patient->setRelation('clinic', $clinic))
            ->filter(fn (Patient $patient) => ! $this->isBlocked($patient) && $this->points($patient) >= $this->banPoints())
            ->values();
    }

    /** The clinic blocks a patient by hand. */
    public function block(Patient $patient): Patient
    {
        if (! $this->isBlocked($patient)) {
            $this->stamp($patient, OnlineBookingBlockReason::MANUAL);
        }

        return $patient;
    }

    /**
     * The clinic lifts a block (or the rules do), on her file and every file
     * linked to it. What happened before this moment stops counting, for
     * the ban and for pauses.
     */
    public function allow(Patient $patient): Patient
    {
        $now = $this->now($patient);

        foreach ($this->linkedFiles($patient)->prepend($patient) as $file) {
            $file->forceFill([
                'online_booking_blocked_at' => null,
                'online_booking_block_reason' => null,
                'online_booking_allowed_at' => $now,
            ])->save();
        }

        return $patient;
    }

    /**
     * The rules lift the bans they set, on her file and every file linked to
     * it, and leave a block the clinic set by hand where it is: only the
     * clinic lifts its own decision.
     */
    private function liftRulesBans(Patient $patient): void
    {
        $now = $this->now($patient);

        foreach ($this->linkedFiles($patient)->prepend($patient) as $file) {
            if ($file->online_booking_blocked_at === null
                || $file->online_booking_block_reason === OnlineBookingBlockReason::MANUAL) {
                continue;
            }

            $file->forceFill([
                'online_booking_blocked_at' => null,
                'online_booking_block_reason' => null,
                'online_booking_allowed_at' => $now,
            ])->save();
        }
    }

    public function banPoints(): int
    {
        return max(1, (int) config('clinic.self_booking.reliability.ban_points'));
    }

    public function banWindowDays(): int
    {
        return max(1, (int) config('clinic.self_booking.reliability.ban_window_days'));
    }

    /**
     * Her outcomes recorded after the clinic last lifted a block, oldest
     * first.
     *
     * @return Collection<int, Outcome>
     */
    private function counted(Patient $patient): Collection
    {
        $outcomes = $this->outcomes->for($patient);
        $allowedAt = $this->wallOf($patient, $this->linkedFiles($patient)->prepend($patient)->max('online_booking_allowed_at'));

        return $allowedAt === null
            ? $outcomes
            : $outcomes->filter(fn (Outcome $outcome): bool => $outcome->closedAt->gt($allowedAt))->values();
    }

    /** @return Collection<int, Outcome> */
    private function inBanWindow(Patient $patient): Collection
    {
        $since = $patient->clinic->currentDay()->subDays($this->banWindowDays())->toDateString();

        return $this->counted($patient)
            ->filter(fn (Outcome $outcome): bool => $outcome->booking->visit_date->toDateString() >= $since)
            ->values();
    }

    /**
     * The end of the pause earned by the latest run of early cancels: the
     * last of `count` inside `days` days, plus the pause.
     *
     * @param  Collection<int, Outcome>  $counted
     */
    private function repeatEarlyCancelEnd(Collection $counted, int $hours): ?Carbon
    {
        $rule = config('clinic.self_booking.reliability.repeat_early_cancel');
        $count = max(1, (int) $rule['count']);

        $early = $counted
            ->filter(fn (Outcome $outcome): bool => $outcome->outcome === BookingOutcome::EARLY_CANCEL)
            ->sortBy(fn (Outcome $outcome) => $outcome->at->getTimestamp())
            ->values();

        $end = null;

        for ($i = $count - 1; $i < $early->count(); $i++) {
            $first = $early[$i - $count + 1]->at;
            $last = $early[$i]->at;

            if ($first->diffInDays($last, true) <= (int) $rule['days']) {
                $end = $last->copy()->addHours($hours);
            }
        }

        return $end;
    }

    /**
     * A ban the rules set lifts once her last visits since it, `lift_after_attended`
     * of them, all came and were all booked by the clinic.
     */
    private function earnedLift(Patient $patient, Patient $blocked): bool
    {
        $needed = max(1, (int) config('clinic.self_booking.reliability.lift_after_attended'));
        $blockedAt = $this->wallOf($patient, $blocked->online_booking_blocked_at);

        $since = $this->outcomes->for($patient)
            ->filter(fn (Outcome $outcome): bool => $outcome->closedAt->gt($blockedAt))
            ->sortBy(fn (Outcome $outcome) => $outcome->at->getTimestamp())
            ->values();

        if ($since->count() < $needed) {
            return false;
        }

        return $since->slice(-$needed)->every(
            fn (Outcome $outcome): bool => $outcome->outcome === BookingOutcome::ATTENDED
                && $outcome->booking->source === BookingSource::CLINIC,
        );
    }

    /** @return Collection<int, Patient> her other files, linked by the clinic */
    private function linkedFiles(Patient $patient): Collection
    {
        return $patient->id === null ? collect() : $this->links->linked($patient);
    }

    private function stamp(Patient $patient, OnlineBookingBlockReason $reason): void
    {
        $patient->forceFill([
            'online_booking_blocked_at' => $this->now($patient),
            'online_booking_block_reason' => $reason,
        ])->save();
    }

    /**
     * The clinic's wall clock, the way booking stamps (`cancelled_at`) are
     * stored — so "recorded after the lift" compares like with like.
     */
    private function now(Patient $patient): Carbon
    {
        return Carbon::now($this->timezone($patient));
    }

    /** A stamp stored on the patient, read back as clinic time. */
    private function wallOf(Patient $patient, ?Carbon $stored): ?Carbon
    {
        return $stored === null ? null : Carbon::parse($stored->format('Y-m-d H:i:s'), $this->timezone($patient));
    }

    private function timezone(Patient $patient): string
    {
        return $patient->clinic?->timezone ?? config('app.timezone');
    }
}
