<?php

namespace App\Livewire\App;

use App\DTOs\V1\Booking\BookingData;
use App\Enums\BookingKind;
use App\Enums\PatientLocation;
use App\Exceptions\ApiException;
use App\Models\Booking;
use App\Models\Branch;
use App\Models\Clinic;
use App\Models\Patient;
use App\Rules\FullName;
use App\Services\V1\Booking\BookingDaysService;
use App\Services\V1\Booking\BookingService;
use App\Services\V1\Booking\DayAvailability;
use App\Services\V1\Booking\PatientBookingService;
use App\Services\V1\Booking\SlotAvailabilityService;
use App\Services\V1\Booking\SlotHoldService;
use App\Services\V1\Patients\PatientSearchService;
use App\Services\V1\Patients\PatientService;
use App\Services\V1\WaitingList\WaitingListService;
use App\Support\HeldSlotSession;
use App\Support\NameKey;
use App\Support\PhoneNumber;
use App\Support\Wire;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

/**
 * Taking a booking: find the patient, pick the visit, pick the time, save.
 *
 * The rules that decide whether a booking is possible — the clinic is open,
 * the slot is free, the visit type is still active — are not asked here. They
 * live in BookingService and SlotAvailabilityService, which is why the same
 * questions get the same answers on the mobile API.
 */
class NewBooking extends ClinicComponent
{
    /** Existing patient, chosen from search. */
    public string $patientSearch = '';

    public ?int $patientId = null;

    /** New patient, typed in. */
    public string $patientName = '';

    public string $phone = '';

    public string $age = '';

    public bool $whatsappOptIn = true;

    /**
     * The typed number already has patients on it and this is somebody else
     * (a child, a mother): a file of their own on the same number.
     */
    public bool $newPatient = false;

    public ?int $visitTypeId = null;

    public string $kind = 'normal';

    public ?string $patientLocation = null;

    public string $date = '';

    public ?string $startTime = null;

    public string $notes = '';

    /**
     * Set when the secretary came here from the call list. The replacement
     * booking is linked to the original inside BookingService, which is what
     * takes the patient off the rebooking worklist.
     */
    #[Url(as: 'rebooking_for', except: null)]
    public ?int $rebookingFor = null;

    /**
     * Set when the secretary came here from the waiting list. Saving takes
     * the patient off it and sends "booked from the waiting list" instead of
     * the confirmation — see WaitingListService::settleForBooking().
     */
    #[Url(as: 'waiting_list', except: null)]
    public ?int $waitingListEntry = null;

    /** Who the waiting-list entry is for, for the banner. */
    public ?string $waitingListPatient = null;

    public ?string $notice = null;

    public bool $failed = false;

    /**
     * The branch the patient is booked at (ELA-18): the one the header is on
     * unless she picks another of hers. Checked on every use, never trusted.
     */
    public ?int $branchId = null;

    /** Shown after a save, so the secretary can hand the link over. */
    public ?string $trackingUrl = null;

    /**
     * The visit the chosen or typed patient already has coming up, worked
     * out when the patient changes rather than on every request (the search
     * box re-renders on each keystroke). Display only, so locked.
     *
     * @var array{date: string, day: string, short_date: string, time: ?string, after_midnight: bool, source: string}|null
     */
    #[Locked]
    public ?array $upcoming = null;

    public function mount(): void
    {
        $clinic = $this->clinic();

        $this->branchId = $this->branch()->id;
        $this->date = $clinic->currentDay()->toDateString();
        $this->visitTypeId = $clinic->visitTypes()->active()->value('id');

        $this->prefillFromRebooking($clinic);
        $this->prefillFromWaitingList($clinic);
        $this->refreshUpcoming();
    }

    /**
     * Coming from the waiting list: the patient, the day they asked for and
     * the visit are known. The id is checked, not trusted — it must be this
     * clinic's and still on the list.
     *
     * The day is the one they are waiting for and stays fixed (see
     * selectDay): the list is for that day only. A day already gone by has
     * nothing left to book from.
     */
    private function prefillFromWaitingList(Clinic $clinic): void
    {
        if ($this->waitingListEntry === null) {
            return;
        }

        try {
            $entry = app(WaitingListService::class)->find($clinic, $this->waitingListEntry);
        } catch (ApiException $e) {
            $this->waitingListEntry = null;
            $this->notice = $e->getMessage();
            $this->failed = true;

            return;
        }

        if ($entry->visit_date->toDateString() < $clinic->currentDay()->toDateString()) {
            $this->waitingListEntry = null;
            $this->notice = __('waiting_list.closed');
            $this->failed = true;

            return;
        }

        $this->patientId = $entry->patient_id;
        $this->patientName = (string) $entry->patient?->name;
        $this->phone = (string) $entry->patient?->phone;
        $this->age = (string) ($entry->patient?->age ?? '');
        $this->waitingListPatient = $this->patientName;
        $this->date = $entry->visit_date->toDateString();
        // Booked at the branch whose list it is (ELA-21).
        $this->branchId = $entry->branch_id ?? $this->branchId;

        if ($entry->visit_type_id !== null
            && $clinic->visitTypes()->active()->whereKey($entry->visit_type_id)->exists()) {
            $this->visitTypeId = $entry->visit_type_id;
        }
    }

    /**
     * Coming from the call list, the patient and the visit are already known —
     * this is the same appointment, on a new day.
     *
     * The id arrives in the query string, so it is checked here rather than
     * trusted: it must be this clinic's, and still awaiting a replacement.
     */
    private function prefillFromRebooking(Clinic $clinic): void
    {
        if ($this->rebookingFor === null) {
            return;
        }

        $original = $clinic->bookings()
            ->awaitingRebooking()
            ->with('patient')
            ->whereKey($this->rebookingFor)
            ->first();

        if ($original === null) {
            // Already rebooked, or never ours. Drop the link and let her book
            // normally rather than failing on save.
            $this->rebookingFor = null;
            $this->notice = __('booking.not_awaiting_rebooking');
            $this->failed = true;

            return;
        }

        $this->patientId = $original->patient_id;
        $this->patientName = (string) $original->patient?->name;
        $this->phone = (string) $original->patient?->phone;
        $this->age = (string) ($original->patient?->age ?? '');

        // Rebooked where it was booked, if she can still book there (ELA-18).
        $this->branchId = $original->branch_id ?? $this->branchId;

        if ($clinic->visitTypes()->active()->whereKey($original->visit_type_id)->exists()) {
            $this->visitTypeId = $original->visit_type_id;
        }
    }

    public function render(): View
    {
        $availability = $this->availability();

        return view('livewire.app.new-booking', [
            'visitTypes' => $this->clinic()->visitTypes()->active()->orderBy('name')->get(),
            'patients' => $this->patientResults(),
            'onPhone' => $this->patientsOnTypedPhone(),
            'canAddOnPhone' => (bool) $this->clinic()->shared_phones_enabled,
            'days' => app(BookingDaysService::class)->window($this->clinic(), branch: $this->bookingBranch()),
            'branches' => $this->bookableBranches(),
            'bookingBranch' => $this->bookingBranch(),
            'availability' => $availability,
            'locations' => PatientLocation::cases(),
        ])->title(__('app.booking.title'));
    }

    /*
    |--------------------------------------------------------------------------
    | Choosing
    |--------------------------------------------------------------------------
    */

    public function selectPatient(int $patientId): void
    {
        try {
            $patient = app(PatientSearchService::class)->find($this->clinic(), $patientId);
        } catch (ApiException $e) {
            // Another clinic's patient, or one just deleted. ApiException
            // renders itself as JSON, which would break the Livewire response.
            $this->notice = $e->getMessage();
            $this->failed = true;

            return;
        }

        $this->patientId = $patient->id;
        $this->patientName = $patient->name;
        $this->phone = $patient->phone;
        $this->age = (string) ($patient->age ?? '');
        $this->patientSearch = '';
        $this->refreshUpcoming();
    }

    /** A typed number may be a patient already on file. */
    public function updatedPhone(): void
    {
        $this->newPatient = false;
        $this->refreshUpcoming();
    }

    public function clearPatient(): void
    {
        $this->patientId = null;
        $this->newPatient = false;
        $this->patientName = '';
        $this->phone = '';
        $this->age = '';

        // A different patient is no longer the one on the waiting list.
        $this->waitingListEntry = null;
        $this->waitingListPatient = null;
        $this->upcoming = null;
    }

    public function selectVisitType(int $visitTypeId): void
    {
        $this->visitTypeId = $visitTypeId;

        // Slots are per visit type, so the chosen one may no longer exist.
        $this->startTime = null;
        $this->releaseHold();
    }

    public function selectKind(string $kind): void
    {
        // An emergency is today, so from the waiting list it only fits a
        // patient waiting for today.
        if ($kind === BookingKind::EMERGENCY->value
            && $this->waitingListEntry !== null
            && $this->date !== $this->clinic()->currentDay()->toDateString()) {
            $this->notice = __('waiting_list.wrong_day', ['date' => $this->date]);
            $this->failed = true;

            return;
        }

        $this->kind = $kind;

        if ($this->isEmergency()) {
            // An emergency is seen now: no slot, and today by definition.
            $this->startTime = null;
            $this->date = $this->clinic()->currentDay()->toDateString();
            $this->patientLocation ??= PatientLocation::INSIDE_CLINIC->value;
            // An emergency takes no slot, so it has no business holding one.
            $this->releaseHold();
        } else {
            $this->patientLocation = null;
        }
    }

    public function selectDay(string $date): void
    {
        // Booking from the waiting list: only the day they are waiting for.
        if ($this->waitingListEntry !== null && $date !== $this->date) {
            return;
        }

        $this->date = $date;
        $this->startTime = null;
        $this->releaseHold();
    }

    /**
     * Claims the slot as soon as it is tapped.
     *
     * The claim moves rather than multiplying — browsing the day never locks
     * up more than one time. If somebody else got there first the screen says
     * so now, while re-picking costs a tap, instead of at save time after the
     * whole form has been filled in.
     */
    public function selectSlot(string $startTime): void
    {
        try {
            $hold = app(SlotHoldService::class)->hold(
                $this->clinic(),
                (int) $this->visitTypeId,
                $this->date,
                $startTime,
                token: $this->holdToken(),
                branch: $this->bookingBranch(),
            );
        } catch (ApiException $e) {
            // Taken between the page rendering and the tap. Re-rendering the
            // grid is what tells her; the message says why it moved.
            $this->startTime = null;
            $this->notice = $e->getMessage();
            $this->failed = true;

            return;
        }

        $this->heldSlot()->remember($this->clinic(), $hold->token, HeldSlotSession::STAFF);
        $this->startTime = $startTime;
        $this->notice = null;
        $this->failed = false;
    }

    /**
     * The slot this screen is sitting on.
     *
     * Claimed the moment a time is tapped, so a patient on the public page and
     * a secretary on the mobile app both see it go rather than each filling in
     * a form only one of them can finish. Holds block everyone alike — there
     * is no override in either direction.
     *
     * Kept in the session rather than on this class. As a public property it
     * was lost on a reload, and a request arriving without its token is told,
     * correctly, that every live hold belongs to somebody else — so the
     * secretary's own claim struck out the slot they had just picked.
     */
    private function holdToken(): ?string
    {
        return $this->heldSlot()->tokenFor($this->clinic(), HeldSlotSession::STAFF);
    }

    private function heldSlot(): HeldSlotSession
    {
        return app(HeldSlotSession::class);
    }

    private function releaseHold(): void
    {
        app(SlotHoldService::class)->release($this->holdToken());

        $this->heldSlot()->forget($this->clinic(), HeldSlotSession::STAFF);
    }

    public function isEmergency(): bool
    {
        return $this->kind === BookingKind::EMERGENCY->value;
    }

    /*
    |--------------------------------------------------------------------------
    | Saving
    |--------------------------------------------------------------------------
    */

    public function save(): void
    {
        $this->validate();

        // A number already on file under other names: book one of them or
        // say this is somebody new, never guess which.
        $onPhone = $this->patientsOnTypedPhone();

        if (! $this->newPatient && $onPhone->isNotEmpty()
            && $onPhone->first(fn (Patient $patient): bool => NameKey::same($patient->name, $this->patientName)) === null) {
            $this->notice = $this->clinic()->shared_phones_enabled
                ? __('app.booking.on_phone_choose')
                : __('app.booking.on_phone_pick_one');
            $this->failed = true;

            return;
        }

        try {
            $booking = app(BookingService::class)->create(
                $this->clinic(),
                new BookingData(
                    patientId: $this->patientId,
                    patientName: $this->patientId === null ? $this->patientName : null,
                    phone: $this->patientId === null ? $this->phone : null,
                    age: $this->age === '' ? null : (int) $this->age,
                    whatsappOptIn: $this->whatsappOptIn,
                    newPatient: $this->patientId === null && $this->newPatient,
                    visitTypeId: (int) $this->visitTypeId,
                    date: $this->date,
                    startTime: $this->isEmergency() ? null : $this->startTime,
                    bookingKind: BookingKind::from($this->kind),
                    patientLocation: $this->patientLocation === null
                        ? null
                        : PatientLocation::from($this->patientLocation),
                    notes: $this->notes === '' ? null : $this->notes,
                    rebookingForBookingId: $this->rebookingFor,
                    waitingListEntryId: $this->waitingListEntry,
                    // The slot this screen has been sitting on. Without it the
                    // write path would refuse the very time it offered.
                    holdToken: $this->holdToken(),
                ),
                auth()->user(),
                $this->bookingBranch(),
            );

            $this->afterSave($booking);
        } catch (ApiException $e) {
            // Rendered as JSON on the API; on a form it belongs on the page.
            $this->notice = $e->getMessage();
            $this->failed = true;
        }
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'patientId' => ['nullable', 'integer'],
            // A name typed for a new patient: three parts. One picked from the
            // list keeps the name already on file.
            'patientName' => [
                'required_without:patientId', 'nullable', 'string', 'max:255',
                Rule::when($this->patientId === null, [new FullName]),
            ],
            'phone' => ['required_without:patientId', 'nullable', 'string', 'max:32'],
            'age' => ['nullable', 'numeric', 'min:0', 'max:130'],
            'visitTypeId' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            'kind' => ['required', 'in:'.implode(',', BookingKind::values())],
            'patientLocation' => [
                $this->isEmergency() ? 'required' : 'nullable',
                'in:'.implode(',', PatientLocation::values()),
            ],
            'startTime' => [
                $this->isEmergency() ? 'nullable' : 'required',
                'nullable',
                'date_format:H:i',
            ],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function validationAttributes(): array
    {
        return [
            'patientName' => __('app.booking.patient_name'),
            'phone' => __('app.booking.phone'),
            'age' => __('app.booking.age'),
            'visitTypeId' => __('app.booking.visit_type'),
            'date' => __('app.booking.day'),
            'startTime' => __('app.booking.slot'),
            'patientLocation' => __('app.booking.patient_location'),
        ];
    }

    private function afterSave(Booking $booking): void
    {
        $this->notice = __('booking.created');

        // Said whenever there is more than one branch to have meant (ELA-18).
        if ($this->clinic()->branches()->count() > 1) {
            $this->notice .= ' · 🏥 '.$booking->branch?->name;
        }

        $this->failed = false;
        $this->trackingUrl = $booking->trackingUrl();

        // The hold was consumed by the booking itself, so this only drops the
        // name the screen was carrying for it.
        $this->heldSlot()->forget($this->clinic(), HeldSlotSession::STAFF);

        // Ready for the next patient, but keep the day the secretary is on.
        // The rebooking link is one-shot: the original is now spoken for, so
        // carrying it into the next booking would only fail.
        $this->reset([
            'patientSearch', 'patientId', 'patientName', 'phone', 'age', 'newPatient',
            'startTime', 'notes', 'patientLocation', 'rebookingFor',
            'waitingListEntry', 'waitingListPatient', 'upcoming',
        ]);

        $this->kind = BookingKind::NORMAL->value;
        $this->whatsappOptIn = true;
    }

    /*
    |--------------------------------------------------------------------------
    | Reading
    |--------------------------------------------------------------------------
    */

    /**
     * @return Collection<int, Patient>
     */
    private function patientResults(): Collection
    {
        if ($this->patientId !== null || mb_strlen(trim($this->patientSearch)) < 2) {
            return collect();
        }

        return collect(app(PatientSearchService::class)
            ->search($this->clinic(), $this->patientSearch, 8)
            ->items());
    }

    /**
     * The visit this patient already has coming up — booked on the website
     * or here — so the secretary is warned before booking another. Never a
     * refusal: a second visit can be what the patient wants.
     *
     * The chosen patient, or the one whose number was typed in.
     */
    private function refreshUpcoming(): void
    {
        $booking = $this->upcomingBooking();

        $this->upcoming = $booking === null ? null : [
            'date' => $booking->visit_date->toDateString(),
            'day' => $booking->visit_date->locale(app()->getLocale())->dayName,
            'short_date' => $booking->visit_date->format('j/n'),
            'time' => $booking->start_at === null ? null : Wire::time($booking->start_at)['display'],
            'after_midnight' => $booking->startsAfterMidnight(),
            'source' => $booking->source->label(),
        ];
    }

    /**
     * Who is already on the typed number, while no patient is chosen.
     *
     * @return Collection<int, Patient>
     */
    private function patientsOnTypedPhone(): Collection
    {
        if ($this->patientId !== null || trim($this->phone) === '') {
            return collect();
        }

        $phone = PhoneNumber::tryParse($this->phone, $this->clinic()->country_code);
        $onPhone = $phone === null ? collect() : app(PatientService::class)->atPhone($this->clinic(), $phone);

        // One patient per number (shared numbers off): a known number books
        // its patient, whatever name is typed, as it always did. Several
        // already there (the switch was on once) still need a pick.
        if (! $this->clinic()->shared_phones_enabled && $onPhone->count() < 2) {
            return collect();
        }

        return $onPhone;
    }

    private function upcomingBooking(): ?Booking
    {
        $clinic = $this->clinic();
        $patients = app(PatientService::class);

        if ($this->patientId !== null) {
            $patient = $clinic->patients()->whereKey($this->patientId)->first();
        } elseif ($this->newPatient) {
            $patient = null;
        } else {
            $phone = trim($this->phone) === '' ? null : PhoneNumber::tryParse($this->phone, $clinic->country_code);
            $patient = $phone === null ? null : $patients->findByPhone($clinic, $phone, $this->patientName);
        }

        return $patient === null ? null : $patients->visitStillToCome($clinic, $patient);
    }

    /**
     * Null for an emergency — it does not take a slot.
     */
    private function availability(): ?DayAvailability
    {
        if ($this->isEmergency() || $this->visitTypeId === null) {
            return null;
        }

        $visitType = $this->clinic()->visitTypes()->active()->whereKey($this->visitTypeId)->first();

        if ($visitType === null) {
            return null;
        }

        return app(SlotAvailabilityService::class)->for(
            $this->clinic(),
            $this->safeDate($this->date),
            $visitType,
            // Everyone else's holds grey a slot out; the one this screen is
            // holding must stay pickable, or she could not book it.
            holdToken: $this->holdToken(),
            branch: $this->bookingBranch(),
        );
    }

    /**
     * Another branch: its own days and slots, so whatever was picked for the
     * last one goes (ELA-18).
     */
    public function selectBranch(int $branchId): void
    {
        if ($this->bookableBranches()->firstWhere('id', $branchId) === null) {
            return;
        }

        $this->releaseHold();
        $this->branchId = $branchId;
        $this->startTime = null;

        // A day this branch is closed shows nothing to book: go to its first
        // open one, as the patient page does.
        $days = collect(app(BookingDaysService::class)->window($this->clinic(), branch: $this->bookingBranch()));
        $current = $days->first(fn (array $day) => $day['date']->toDateString() === $this->date);

        if ($current === null || ! $current['is_open']) {
            $open = $days->first(fn (array $day) => $day['is_open']);
            $this->date = $open === null ? $this->date : $open['date']->toDateString();
        }
    }

    /**
     * Branches she can book at: hers, active, with working hours (ELA-18).
     *
     * @return Collection<int, Branch>
     */
    private function bookableBranches(): Collection
    {
        // Read once per request: render, the chip and every write ask.
        return $this->bookable ??= auth()->user()->accessibleBranches($this->clinic())
            ->whereIn('id', app(PatientBookingService::class)->branches($this->clinic())->pluck('id'))
            ->values();
    }

    /** @var Collection<int, Branch>|null see bookableBranches() */
    private ?Collection $bookable = null;

    /**
     * The picked branch if she still may book there, else the one she is on.
     */
    private function bookingBranch(): Branch
    {
        $branch = $this->bookableBranches()->firstWhere('id', $this->branchId) ?? $this->branch();
        $this->branchId = $branch->id;

        return $branch;
    }
}
