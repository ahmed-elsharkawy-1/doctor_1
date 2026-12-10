<?php

namespace App\Livewire\Patient;

use App\Enums\BookingConfirmVersion;
use App\Enums\OtpChannel;
use App\Exceptions\ApiException;
use App\Exceptions\BookingConfirmVersionChanged;
use App\Models\Booking;
use App\Models\Branch;
use App\Models\Clinic;
use App\Models\VisitType;
use App\Models\WaitingListEntry;
use App\Rules\FullName;
use App\Services\V1\Booking\PatientBookingService;
use App\Services\V1\Booking\SlotAvailabilityService;
use App\Services\V1\Booking\SlotGroup;
use App\Support\BookingDevice;
use App\Support\HeldSlotSession;
use App\Support\PhoneNumber;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The public booking page — the one screen a patient uses to book themselves.
 *
 * **Nothing on this class may be trusted.** Livewire's public properties are
 * whatever the browser last sent, and this page has no login at all: anybody
 * can post `step: 4` straight at `/livewire/update`. So `$step` chooses only
 * between the three screens that come *before* verification, all of which are
 * harmless, and the real stage is derived from the session on every render —
 * see stage().
 *
 * The component orchestrates and renders. Every rule lives in
 * PatientBookingService, which re-asks each one before it writes, because the
 * render that offered the choice happened on data the browser could since have
 * changed.
 */
class BookVisit extends Component
{
    public string $slug = '';

    /**
     * Which of the pre-verification screens to show: 1 the week, 2 the
     * details, 3 the code. It can never select the appointment screen —
     * stage() decides that from the session.
     */
    public int $step = 1;

    /**
     * The branch the patient is booking at (ELA-18). `?b=` on a branch's own
     * link preselects it; checked against the bookable branches on every
     * use, so an edited value only ever falls back to the first.
     */
    #[Url(as: 'b', except: null)]
    public ?int $branchId = null;

    public string $name = '';

    public string $phone = '';

    public string $code = '';

    /**
     * The channel the patient picked for their code, when the admin has both
     * on. Empty for the usual one. Checked again on the server when the code
     * is sent, so an edited value can only ever get the usual channel.
     */
    public string $otpVia = '';

    public ?int $visitTypeId = null;

    public string $date = '';

    public ?string $startTime = null;

    /**
     * Which stretch of the day is open, if any.
     *
     * The first one with anything free opens by itself. A page where every
     * stretch is shut shows no slots at all, which reads as a finished screen
     * rather than one waiting to be opened — the patient came to pick a time
     * and cannot see a single one. One stretch open says what these rows are
     * and that the others behave the same way, at the cost of about three rows
     * of scrolling.
     */
    public ?int $openGroup = null;

    /**
     * Whether the patient has worked the accordion themselves.
     *
     * Only to tell "not opened yet" from "deliberately closed": without it,
     * closing the stretch that opened by itself would reopen on the very next
     * render.
     */
    public bool $pickedGroup = false;

    /**
     * Set after a successful booking. Re-checked against the verified phone on
     * every render, so pointing it at somebody else's booking shows nothing.
     */
    public ?int $confirmedBookingId = null;

    /**
     * Set after joining a full day's waiting list. Re-checked against the
     * verified phone on every render, the same as the booking above.
     */
    public ?int $waitingEntryId = null;

    /** Whether the "how the waiting list works" sheet is open. */
    public bool $showWaitingSheet = false;

    /**
     * The popup open before booking, by its version — null while closed.
     *
     * Only ever "what the patient was shown": the server works the version
     * out itself when they open it and again when they confirm, so an edited
     * value can at worst make confirm() re-show the popup.
     */
    public ?string $confirmVersion = null;

    public ?string $notice = null;

    public bool $failed = false;

    private ?Clinic $resolved = null;

    /**
     * The day strip, built once per request.
     *
     * @var list<array<string, mixed>>|null
     */
    private ?array $days = null;

    /** @var Collection<int, Branch>|null see bookableBranches() */
    private ?Collection $bookable = null;

    public function mount(string $slug): void
    {
        $this->slug = $slug;

        $clinic = $this->clinic();

        // Which browser this is, for "same browser, another number" (booking
        // reliability). A cookie of our own, not a fingerprint; none at all
        // unless the clinic has the detection on.
        if ($clinic->device_detection_enabled) {
            app(BookingDevice::class)->ensure();
        }
        $this->bookingBranch();

        // The proof of the phone is in the session and survives a reload; the
        // name is a property on this class and does not. Without this, coming
        // back inside the verified window lands on the appointment screen with
        // no name — and confirm() then refuses on a field that screen does not
        // show, which is a dead end with nothing to press.
        //
        // The clinic's record wins over anything typed, which is also what
        // PatientService does: a name only ever creates a patient, it never
        // renames one.
        $patient = $this->service()->verifiedPatient($clinic);

        if ($patient !== null) {
            $this->name = $patient->name;
        }

        // Prefilled either way, so the details screen is never blank for
        // somebody whose number this browser has already proved.
        $this->phone = $this->service()->verifiedPhone($clinic) ?? '';

        $this->visitTypeId = $this->service()->defaultVisitType($clinic, $patient)?->id;

        // The first day with room, not today.
        //
        // startPickingATime() does this too, but only on the way *into* the
        // appointment screen. A reload never crosses that line — the session
        // is already verified, so stage() lands straight on 'appointment' —
        // and today, which may well be full or closed, would be selected with
        // nothing under it. After the visit type, because how long a visit
        // takes decides how many fit and therefore which day is the first with
        // room.
        $this->date = $this->service()->firstBookableDate(
            $clinic,
            $this->selectedVisitType(),
            $this->days($clinic),
            $this->bookingBranch(),
        );
    }

    /**
     * The window, counted against the visit type in play.
     *
     * Memoised because a full page load needs it twice — once in mount() to
     * pick the opening day, once to render the strip — and building it walks
     * every day in the window working out how many visits still fit.
     *
     * Nothing clears it, and nothing needs to. A Livewire component is built
     * fresh for every request and this property is private, so it never
     * outlives one; and inside a request the two things that would change the
     * answer — the visit type, and writing a booking — are both settled by an
     * action before render() asks. Call this before either and the strip goes
     * stale.
     *
     * @return list<array<string, mixed>>
     */
    private function days(Clinic $clinic): array
    {
        return $this->days ??= $this->service()->overview($clinic, $this->selectedVisitType(), $this->bookingBranch());
    }

    public function render(): View
    {
        $clinic = $this->clinic();
        $stage = $this->stage();
        $availability = $stage === 'appointment' ? $this->availability() : null;

        $slotGroups = $availability === null
            ? []
            : $this->service()->slotGroups($clinic, $availability, $this->bookingBranch());

        // Here rather than in the day and visit-type handlers: this is the one
        // place the groups are already built, and working out which stretch
        // has a free slot anywhere else would mean querying the day twice.
        $this->openFirstFreeGroup($slotGroups);

        // Only for a selected day with nothing free: what the waiting list
        // offers there, if anything.
        $waitingOffer = $stage === 'appointment' && $availability !== null && ! $availability->hasAvailableSlot()
            ? $this->service()->waitingListOffer($clinic, $this->date, $this->bookingBranch())
            : null;

        return view('livewire.patient.book-visit', [
            'clinic' => $clinic,
            // Branch cards only when there is a choice (ELA-18).
            'branches' => $this->bookableBranches(),
            'branch' => $this->bookingBranch(),
            'doctor' => $clinic->doctor,
            'stage' => $stage,
            // The same day list either way, counted against whichever visit
            // type is in play — how long a visit takes changes how many of
            // them fit, so the dot on each day has to follow the choice.
            'days' => in_array($stage, ['overview', 'appointment'], true)
                ? $this->days($clinic)
                : [],
            'visitTypes' => $this->service()->visitTypes($clinic),
            'availability' => $stage === 'appointment' ? $availability : null,
            'slotGroups' => $slotGroups,
            // The summary reads the picked time back under the day; past
            // midnight it has to say so, or 1:00 ص reads as that morning.
            'pickedAfterMidnight' => $stage === 'appointment'
                && filled($this->date)
                && filled($this->startTime)
                && app(SlotAvailabilityService::class)
                    ->startAt($clinic, $this->date, (string) $this->startTime, $this->bookingBranch())
                    ->toDateString() !== $this->date,
            'upcoming' => $stage === 'upcoming' ? $this->upcoming() : null,
            'whoOptions' => $stage === 'who' ? $this->service()->patientsOnVerifiedPhone($clinic) : collect(),
            'phoneHasRoom' => $stage === 'who' && $this->service()->phoneHasRoom($clinic),
            'waitingOffer' => $waitingOffer,
            // The other way out of a full day: the next one with room.
            // Offered on a full day with or without a list: the way out of a
            // full day is the next one with room.
            'nextFreeDay' => $stage === 'appointment' && $availability !== null && ! $availability->hasAvailableSlot()
                ? $this->service()->nextFreeDay($this->days($clinic), $this->date)
                : null,
            // Whether a full day may be tapped at all. Without a list there
            // is nothing to do on one, so it stays shut.
            'waitingListOpen' => $this->bookingBranch()?->offersWaitingList() ?? false,
            'waitingEntry' => $stage === 'waitlisted' ? $this->waitingEntry() : null,
            'blockedMessage' => $stage === 'blocked' ? $this->service()->blockedMessage($clinic) : null,
            'confirmed' => $stage === 'done' ? $this->confirmed() : null,
            'verifiedPhone' => $this->service()->verifiedPhone($clinic),
            'whatsappUrl' => $this->service()->clinicWhatsAppUrl($clinic),
            'clinicPhone' => $clinic->phone === null
                ? null
                : PhoneNumber::tryParse($clinic->phone, $clinic->country_code),
            // One fewer step when there is no code to confirm, so the counter
            // never promises a screen the patient will not see.
            'stepNumber' => match ($stage) {
                'details' => 1,
                'code' => 2,
                'appointment' => $this->service()->requiresOtp($this->clinic()) ? 3 : 2,
                default => null,
            },
            'stepCount' => $this->service()->requiresOtp($this->clinic()) ? 3 : 2,
            'requiresOtp' => $this->service()->requiresOtp($this->clinic()),
            'sendsWhatsApp' => $clinic->sendsWhatsApp(),
            'otpChoices' => $otpChoices = $this->service()->otpChoices(),
            // What the page says the code arrives by: the patient's pick
            // while the admin still allows it, the usual channel otherwise.
            'otpPicked' => $otpPicked = in_array(OtpChannel::tryFrom($this->otpVia), $otpChoices, true)
                ? OtpChannel::from($this->otpVia)
                : $otpChoices[0],
            'otpChannel' => $otpPicked->label(),
            'holdMinutes' => (int) config('clinic.self_booking.hold_ttl_minutes'),
            'showPrice' => (bool) config('clinic.self_booking.show_price'),
            'codeLength' => (int) config('clinic.self_booking.otp.length'),
            'codeMinutes' => (int) config('clinic.self_booking.otp.ttl_minutes'),
            'resendSeconds' => (int) config('clinic.self_booking.otp.resend_cooldown'),
            ...$this->codeChannelView($clinic, $stage),
        ])
            ->layout('components.layouts.patient')
            ->title(__('booking.self_booking.title', [
                'doctor' => $clinic->doctor?->name ?? $clinic->name,
            ]));
    }

    /*
    |--------------------------------------------------------------------------
    | Where we actually are
    |--------------------------------------------------------------------------
    */

    /**
     * The stage, derived — never taken from the request.
     *
     * Before the phone is proved, `$step` picks among three screens that ask
     * for nothing and write nothing. After it is proved, the page goes where
     * the patient's own situation says it should. There is no arrangement of
     * properties that reaches 'appointment' without a verified session.
     */
    private function stage(): string
    {
        $clinic = $this->clinic();

        if ($this->service()->verifiedPhone($clinic) === null) {
            return match ($this->step) {
                2 => 'details',
                // Never the code screen when there is no code to ask for —
                // $step is client-editable, so this is a guard, not a branch.
                3 => $this->service()->requiresOtp($this->clinic()) ? 'code' : 'details',
                default => 'overview',
            };
        }

        if ($this->confirmed() !== null) {
            return 'done';
        }

        if ($this->waitingEntry() !== null) {
            return 'waitlisted';
        }

        // Verified, but we have no name to book under: a first-time patient
        // who proved their number and then reloaded before finishing. There is
        // no record to recover it from, so ask again rather than show a screen
        // whose only button refuses.
        if (trim($this->name) === '') {
            return 'details';
        }

        // Several people book from one number (a mother for her children).
        // When the typed name is not one already on it, ask who this is
        // rather than book it under whoever happens to be on file.
        if ($this->service()->whoChooses($clinic, $this->name)) {
            return 'who';
        }

        if ($this->upcoming() !== null) {
            return 'upcoming';
        }

        // After the booking they already have: that one is kept, and showing
        // it is more use to them than a refusal.
        if ($this->service()->isBlocked($clinic)) {
            return 'blocked';
        }

        return 'appointment';
    }

    /*
    |--------------------------------------------------------------------------
    | Moving through it
    |--------------------------------------------------------------------------
    */

    /**
     * Somebody else's move changed this day.
     *
     * The body is empty on purpose: the work is the re-render this triggers,
     * which re-reads availability through the same service the first render
     * used. There is no separate "refresh" path to keep in step.
     *
     * A slot this browser is holding stays held — availability is asked with
     * our own hold token, so our claim survives the redraw.
     */
    #[On('slots-changed')]
    public function slotsChanged(): void {}

    public function start(): void
    {
        $this->step = 2;
        $this->clearNotice();
    }

    public function back(): void
    {
        $this->step = max(1, $this->step - 1);
        $this->clearCode();
        $this->clearNotice();
    }

    public function sendCode(): void
    {
        $this->validate([
            'name' => ['required', 'string', 'max:255', new FullName],
            'phone' => ['required', 'string', 'max:32'],
        ]);

        $sent = true;

        // By reference, not an arrow function: that would copy `$sent` before
        // the action had set it.
        $notice = function () use (&$sent): ?string {
            return match (true) {
                ! $this->service()->requiresOtp($this->clinic()) => null,
                $sent => $this->fallbackNotice() ?? __('patient.otp.sent'),
                default => __('patient.otp.still_valid'),
            };
        };

        $this->run(function () use (&$sent): void {
            $clinic = $this->clinic();

            // Verification switched off: the number is parsed and believed,
            // and the patient goes straight to choosing a time. Same session,
            // same guards after this point — only the proof is missing.
            if (! $this->service()->requiresOtp($this->clinic())) {
                $this->service()->acceptPhoneUnverified($clinic, $this->phone);
                $this->startPickingATime($clinic);

                return;
            }

            $sent = $this->service()->requestCode(
                $clinic, $this->phone, request()->ip(), OtpChannel::tryFrom($this->otpVia),
            );

            $this->clearCode();
            $this->step = 3;
        }, $notice);
    }

    /**
     * A new code. `$via` is the "send it by SMS / on WhatsApp" link; the
     * service ignores it unless the admin allows that switch.
     */
    public function resendCode(?string $via = null): void
    {
        $this->run(function () use ($via): void {
            $this->service()->resendCode(
                $this->clinic(), $this->phone, request()->ip(), OtpChannel::tryFrom((string) $via),
            );
            $this->clearCode();
        }, fn (): string => $this->fallbackNotice() ?? __('patient.otp.sent'));
    }

    /**
     * "We could not send on WhatsApp, so we sent it by SMS", when the newest
     * code went out on the fallback channel. Null when it did not.
     */
    private function fallbackNotice(): ?string
    {
        $current = $this->service()->currentCode($this->clinic(), $this->phone);

        return $current?->fell_back
            ? __('patient.otp.fell_back_to.'.$current->channel->value)
            : null;
    }

    public function verifyCode(): void
    {
        $this->validate(['code' => ['required', 'string']]);

        $this->run(function (): void {
            $clinic = $this->clinic();

            $this->service()->verifyCode($clinic, $this->phone, $this->code);

            $this->startPickingATime($clinic);
            $this->clearCode();
        }, __('patient.otp.verified'), function (): void {
            // Refused. The digits on screen are known to be wrong, and the
            // field behind the boxes cannot be edited a character at a time —
            // so leaving them there only invites the same code again.
            $this->clearCode();
        });
    }

    /**
     * Empties the code, on the server and in the browser.
     *
     * Both halves are needed. `wire:model` here is deferred, so after a
     * re-render the input still holds whatever was typed into it — and the
     * script that mirrors it into the boxes reads that value back and paints
     * the old code straight over the cleared one. Asking a patient for a new
     * code while the previous one is still sitting in the boxes is how they
     * submit the expired one again.
     */
    private function clearCode(): void
    {
        $this->code = '';
        $this->dispatch('code-cleared');
    }

    /**
     * Everything the slot screen needs on arrival, however the patient got
     * there. A returning patient usually wants the visit type they had last
     * time, and the day starts at the first one with room.
     *
     * mount() settles both as well, for a reload that lands here without
     * passing through. This runs when verification has just told us who the
     * patient is, which can change the visit type and so the day.
     */
    private function startPickingATime(Clinic $clinic): void
    {
        $this->visitTypeId = $this->service()
            ->defaultVisitType($clinic, $this->service()->verifiedPatient($clinic))?->id;

        $this->date = $this->service()->firstBookableDate(
            $clinic,
            $this->selectedVisitType(),
            $this->days($clinic),
        );
    }

    /** One of the patients already on the number is booking. */
    public function choosePatient(int $patientId): void
    {
        $this->run(function () use ($patientId): void {
            $clinic = $this->clinic();
            $this->service()->choosePatient($clinic, $patientId);

            $patient = $this->service()->verifiedPatient($clinic);
            if ($patient !== null) {
                $this->name = $patient->name;
            }

            $this->startPickingATime($clinic);
        }, null);
    }

    /** Somebody not yet on the number, under the name they typed. */
    public function chooseNewPatient(): void
    {
        $this->run(function (): void {
            $clinic = $this->clinic();
            $this->service()->choosePatient($clinic, null);

            $this->startPickingATime($clinic);
        }, null);
    }

    /** Back to the details screen with the proof dropped. */
    public function changeNumber(): void
    {
        $this->releaseHold();
        $this->service()->forgetVerification($this->clinic());

        $this->step = 2;
        $this->clearCode();
        $this->clearNotice();
    }

    /*
    |--------------------------------------------------------------------------
    | Choosing a time
    |--------------------------------------------------------------------------
    */

    public function selectVisitType(int $visitTypeId): void
    {
        $this->visitTypeId = $visitTypeId;
        $this->showWaitingSheet = false;
        $this->forgetOpenGroup();
        $this->startTime = null;
        $this->releaseHold();
        $this->clearNotice();
    }

    /** Opens a stretch, or closes the one already open. */
    public function toggleGroup(int $index): void
    {
        $this->pickedGroup = true;
        $this->openGroup = $this->openGroup === $index ? null : $index;
    }

    /**
     * Another branch: its own days and times, so the day and slot picked for
     * the last one go, and the first day with room there is picked (ELA-18).
     */
    public function selectBranch(int $branchId): void
    {
        $branch = $this->bookableBranches()->firstWhere('id', $branchId);

        if ($branch === null) {
            return;
        }

        $this->branchId = $branch->id;
        $this->days = null;
        $this->showWaitingSheet = false;
        $this->forgetOpenGroup();
        $this->startTime = null;
        $this->releaseHold();
        $this->clearNotice();
        // Built once here and kept for the render that follows.
        $this->date = $this->service()->firstBookableDate(
            $this->clinic(),
            $this->selectedVisitType(),
            $this->days($this->clinic()),
            $branch,
        );
    }

    public function selectDay(string $date): void
    {
        $this->date = $date;
        $this->showWaitingSheet = false;
        $this->forgetOpenGroup();
        $this->startTime = null;
        $this->releaseHold();
        $this->clearNotice();
    }

    /**
     * A different day is a different set of stretches, so the choice made on
     * the old one means nothing here and the first free stretch opens again.
     */
    private function forgetOpenGroup(): void
    {
        $this->openGroup = null;
        $this->pickedGroup = false;
    }

    /**
     * Opens the first stretch with a free slot, once.
     *
     * Deliberately not re-run against a stretch that is already open: a slot
     * taken elsewhere can empty the open stretch mid-visit, and moving the
     * page out from under somebody reading it is worse than leaving them on a
     * stretch whose rows have gone. Day and visit type reset it; nothing else
     * does.
     *
     * @param  list<SlotGroup>  $groups
     */
    private function openFirstFreeGroup(array $groups): void
    {
        if ($this->pickedGroup || $this->openGroup !== null) {
            return;
        }

        foreach ($groups as $group) {
            if ($group->hasAnythingFree()) {
                $this->openGroup = $group->index;

                return;
            }
        }
    }

    /**
     * Claims the slot as it is tapped, so everybody else sees it go. If
     * somebody was faster the page says so now, while re-picking costs a tap.
     */
    public function selectSlot(string $startTime): void
    {
        $this->run(function () use ($startTime): void {
            // Its own token goes in, so the claim moves rather than a second
            // one appearing beside it.
            $token = $this->service()->holdSlot(
                $this->clinic(),
                (int) $this->visitTypeId,
                $this->date,
                $startTime,
                $this->holdToken(),
                $this->bookingBranch(),
            );

            $this->heldSlot()->remember($this->clinic(), $token);

            $this->startTime = $startTime;
        }, null, function (): void {
            $this->startTime = null;
        });
    }

    /**
     * The popup before booking. Which version is the server's call, made
     * here from the clock and the clinic's reminder settings; nothing is
     * written until its primary button calls confirm().
     */
    public function openConfirm(): void
    {
        $this->validateBooking();
        $this->clearNotice();

        $this->confirmVersion = $this->service()->confirmVersion(
            $this->clinic(),
            $this->date,
            (string) $this->startTime,
            $this->bookingBranch(),
        )->value;
    }

    /** «رجوع», Escape, or a tap outside: closes the popup, cancels nothing. */
    public function closeConfirm(): void
    {
        $this->confirmVersion = null;
    }

    public function confirm(): void
    {
        $this->validateBooking();

        try {
            $this->run(function (): void {
                $booking = $this->service()->confirm(
                    $this->clinic(),
                    $this->name,
                    (int) $this->visitTypeId,
                    $this->date,
                    (string) $this->startTime,
                    $this->holdToken(),
                    $this->bookingBranch(),
                    BookingConfirmVersion::tryFrom((string) $this->confirmVersion),
                );

                $this->confirmedBookingId = $booking->id;
                $this->heldSlot()->forget($this->clinic());
                $this->startTime = null;
                $this->confirmVersion = null;
            }, null, function (): void {
                // The refusal is on the page behind it.
                $this->confirmVersion = null;
            });
        } catch (BookingConfirmVersionChanged $e) {
            // Opened before the reminder went out, tapped after it: nothing
            // was booked. Show the popup that applies now; the slot is still
            // held, so tapping again books it.
            $this->confirmVersion = $e->current->value;
        }
    }

    private function validateBooking(): void
    {
        $this->validate([
            'name' => ['required', 'string', 'max:255', new FullName],
            'visitTypeId' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            'startTime' => ['required', 'date_format:H:i'],
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | The waiting list
    |--------------------------------------------------------------------------
    */

    /** The sheet explaining the list, before anything is written. */
    public function openWaitingSheet(): void
    {
        $this->showWaitingSheet = true;
        $this->clearNotice();
    }

    public function closeWaitingSheet(): void
    {
        $this->showWaitingSheet = false;
    }

    public function joinWaitingList(): void
    {
        $this->validate([
            'name' => ['required', 'string', 'max:255', new FullName],
            'visitTypeId' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);

        $this->run(function (): void {
            $entry = $this->service()->joinWaitingList(
                $this->clinic(),
                $this->name,
                (int) $this->visitTypeId,
                $this->date,
                $this->bookingBranch(),
            );

            $this->waitingEntryId = $entry->id;
        }, null);

        $this->showWaitingSheet = false;
    }

    /** Already on this day's list: show them their place. */
    public function showWaitingEntry(int $entryId): void
    {
        $this->waitingEntryId = $this->service()->waitingEntry($this->clinic(), $entryId)?->id;
    }

    public function leaveWaitingList(): void
    {
        if ($this->waitingEntryId !== null) {
            $this->service()->leaveWaitingList($this->clinic(), $this->waitingEntryId);
        }

        $this->waitingEntryId = null;
        $this->notice = __('waiting_list.patient.left');
        $this->failed = false;
    }

    /*
    |--------------------------------------------------------------------------
    | Reading
    |--------------------------------------------------------------------------
    */

    public function clinic(): Clinic
    {
        // Re-resolved from the URL each request. A slug sent in the payload
        // would be a way to book at a clinic this page never opened.
        return $this->resolved ??= $this->service()->clinicFor($this->slug);
    }

    private function availability(): mixed
    {
        $visitType = $this->selectedVisitType();

        return $visitType === null
            ? null
            : $this->service()->availability($this->clinic(), $visitType, $this->date, $this->holdToken(), $this->bookingBranch());
    }

    public function selectedVisitType(): ?VisitType
    {
        return $this->service()->visitTypes($this->clinic())->firstWhere('id', $this->visitTypeId);
    }

    private function upcoming(): ?Booking
    {
        return $this->service()->upcomingBooking($this->clinic());
    }

    /**
     * The booking just made — matched against the verified phone, so a tampered
     * id shows nothing rather than somebody else's appointment.
     */
    private function confirmed(): ?Booking
    {
        $phone = $this->service()->verifiedPhone($this->clinic());

        if ($this->confirmedBookingId === null || $phone === null) {
            return null;
        }

        return $this->clinic()->bookings()
            ->with(['patient', 'visitType'])
            ->whereKey($this->confirmedBookingId)
            ->whereHas('patient', fn ($query) => $query->where('phone', $phone))
            ->first();
    }

    private function waitingEntry(): ?WaitingListEntry
    {
        return $this->service()->waitingEntry($this->clinic(), $this->waitingEntryId);
    }

    /*
    |--------------------------------------------------------------------------
    | Plumbing
    |--------------------------------------------------------------------------
    */

    /**
     * The branch picked, if a patient can still book there; else the first
     * that can. Null only when no branch takes bookings.
     */
    private function bookingBranch(): ?Branch
    {
        $branch = $this->service()->branchFor($this->clinic(), $this->branchId, $this->bookableBranches());

        // Kept in the URL (`?b=`) only when there is a choice to keep: a
        // one-branch clinic's links stay as they were.
        $this->branchId = $this->bookableBranches()->count() > 1 ? $branch?->id : null;

        return $branch;
    }

    /**
     * The branches a patient can book at, read once per request: every
     * step asks, and each asking was a query.
     *
     * @return Collection<int, Branch>
     */
    private function bookableBranches(): Collection
    {
        return $this->bookable ??= $this->service()->branches($this->clinic());
    }

    private function service(): PatientBookingService
    {
        return app(PatientBookingService::class);
    }

    private function heldSlot(): HeldSlotSession
    {
        return app(HeldSlotSession::class);
    }

    /**
     * The slot this browser is sitting on.
     *
     * Read from the session rather than held on this class. As a public
     * property it was rebuilt from the browser on every request and lost on a
     * reload — and a request carrying no token is told, correctly, that every
     * live hold belongs to somebody else, so the patient's own claim struck
     * out their own slot until it lapsed.
     */
    private function holdToken(): ?string
    {
        return $this->heldSlot()->tokenFor($this->clinic());
    }

    private function releaseHold(): void
    {
        $this->service()->releaseSlot($this->holdToken());

        $this->heldSlot()->forget($this->clinic());
    }

    private function clearNotice(): void
    {
        $this->notice = null;
        $this->failed = false;
    }

    /**
     * Where the code on screen went, and the other channel the patient may
     * ask for once the resend cooldown is over.
     *
     * Nothing for a code that never went out: every channel refused it, the
     * page already says so, and "sent on WhatsApp" about it would be false.
     *
     * `codeId` keys the countdown, so each new code starts a fresh one:
     * Alpine keeps its state across Livewire renders otherwise, and the
     * link would show at once after a resend.
     *
     * @return array{codeId: ?int, codeChannel: ?string, codeSentOn: ?string, switchChannel: ?OtpChannel, switchInSeconds: int}
     */
    private function codeChannelView(Clinic $clinic, string $stage): array
    {
        $current = $stage === 'code' ? $this->service()->currentCode($clinic, $this->phone) : null;

        if ($current === null || $current->sent_at === null) {
            return ['codeId' => null, 'codeChannel' => null, 'codeSentOn' => null, 'switchChannel' => null, 'switchInSeconds' => 0];
        }

        $cooldown = (int) config('clinic.self_booking.otp.resend_cooldown');

        return [
            'codeId' => $current->id,
            'codeChannel' => $current->channel->label(),
            'codeSentOn' => __('patient.otp.sent_on.'.$current->channel->value),
            'switchChannel' => $this->service()->otherOtpChannel($clinic, $this->phone),
            'switchInSeconds' => max(0, $cooldown - (int) $current->created_at->diffInSeconds(now(), true)),
        ];
    }

    /**
     * ApiException renders itself as a JSON envelope, which would break the
     * Livewire response — so it is caught and shown on the page instead. The
     * message is already translated.
     *
     * @param  string|Closure|null  $success  a closure is read after the action,
     *                                        for a notice that depends on what it did
     * @param  callable|null  $onFailure  tidy-up when the action was refused
     */
    private function run(callable $action, string|Closure|null $success, ?callable $onFailure = null): void
    {
        try {
            $action();

            $this->notice = $success instanceof Closure ? $success() : $success;
            $this->failed = false;
        } catch (ApiException $e) {
            $this->notice = $e->getMessage();
            $this->failed = true;

            if ($onFailure !== null) {
                $onFailure();
            }
        }
    }
}
