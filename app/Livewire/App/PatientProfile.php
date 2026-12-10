<?php

namespace App\Livewire\App;

use App\Enums\ApiErrorCode;
use App\Enums\WhatsAppOptOutSource;
use App\Exceptions\ApiException;
use App\Http\Requests\Api\V1\Patients\UpdatePatientRequest;
use App\Models\Booking;
use App\Models\Patient;
use App\Services\Results\V1\Patients\OnlineBookingStatusResult;
use App\Services\Results\V1\Patients\WhatsAppConsentResult;
use App\Services\V1\Patients\OnlineBookingService;
use App\Services\V1\Patients\PatientSearchService;
use App\Services\V1\Patients\PatientService;
use App\Services\V1\Patients\WhatsAppConsentService;
use App\Services\V1\Reliability\PatientClassifier;
use App\Services\V1\Reliability\PatientLinks;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;

/**
 * One patient: who they are, and every visit they have had.
 *
 * History deliberately includes cancellations and no-shows — a pattern of
 * them is exactly what the secretary needs to see before booking again.
 */
class PatientProfile extends ClinicComponent
{
    public int $patientId;

    /** The outcome of the last action, shown once. */
    public ?string $notice = null;

    public bool $failed = false;

    /** The name and phone form, open only while the secretary edits. */
    public bool $editing = false;

    public string $name = '';

    public string $phone = '';

    public function mount(int $patient): void
    {
        $this->requireAbility('patients.view');

        $this->patientId = $patient;

        // Resolved here so another clinic's id is a 404 on arrival rather
        // than an empty page.
        $this->patient();
    }

    public function render(): View
    {
        $patient = $this->patient();
        $history = $this->history($patient);

        return view('livewire.app.patient-profile', [
            'patient' => $patient,
            'history' => $history,
            'showBranches' => $this->clinic()->branches()->count() > 1,
            'summary' => app(PatientSearchService::class)->summary($history),
            'canSeePrices' => auth()->user()?->hasAbility('prices.view') ?? false,
            // The same reading the API returns, so the two never disagree.
            'onlineBooking' => (new OnlineBookingStatusResult($patient, app(OnlineBookingService::class)))->toArray(),
            'canEdit' => auth()->user()?->hasAbility('bookings.manage') ?? false,
            'canSwitchOnlineBooking' => auth()->user()?->hasAbility('bookings.manage') ?? false,
            'whatsApp' => (new WhatsAppConsentResult($patient))->toArray(),
            // Newest first, with who made each one.
            'changes' => $patient->detailChanges()->with('changedBy:id,name')->get(),
            // Files on other numbers that may be her, and those the clinic
            // already said are her (booking reliability).
            'matches' => $matches = app(PatientLinks::class)->possibleMatches($patient),
            // Those raised by the browser rather than the name say so.
            'deviceMatchIds' => collect(app(PatientLinks::class)->deviceMatchesFor($this->clinic(), collect([$patient]))[$patient->id] ?? [])->pluck('id')->all(),
            'matchRecords' => app(PatientClassifier::class)->forPatients($this->clinic(), $matches->pluck('id')),
            'classesOn' => (bool) $this->clinic()->reliability_classes_enabled,
            'linkedFiles' => app(PatientLinks::class)->linked($patient),
            'canLink' => auth()->user()?->hasAbility('bookings.manage') ?? false,
        ])->title($patient->name);
    }

    public function startEditing(): void
    {
        $this->requireAbility('bookings.manage');

        $patient = $this->patient();
        $this->name = $patient->name;
        $this->phone = (string) $patient->phone;
        $this->editing = true;
        $this->resetErrorBag();
    }

    public function cancelEditing(): void
    {
        $this->editing = false;
        $this->resetErrorBag();
    }

    /**
     * Saves the corrected name and phone. A number that is already another
     * patient's is refused under the phone field, naming whose it is.
     */
    public function saveDetails(): void
    {
        $this->requireAbility('bookings.manage');

        $this->name = trim($this->name);

        $this->validate(UpdatePatientRequest::detailRules($this->patient()->name), [
            'name.required' => __('patient.edit.name_required'),
            'phone.required' => __('patient.edit.phone_required'),
        ]);

        try {
            app(PatientService::class)->updateDetails($this->clinic(), $this->patient(), $this->name, $this->phone, auth()->user());
        } catch (ApiException $e) {
            // The two phone refusals go under the phone field; anything else
            // is not about either field, so it is a notice for the page.
            if (in_array($e->errorCode, [ApiErrorCode::DUPLICATE_PHONE, ApiErrorCode::INVALID_PHONE_NUMBER], true)) {
                $this->addError('phone', $e->getMessage());
            } else {
                $this->notice = $e->getMessage();
                $this->failed = true;
            }

            return;
        }

        $this->editing = false;
        $this->notice = __('patient.edit.saved');
        $this->failed = false;
    }

    /** Stops every WhatsApp message to the patient, until turned back on here. */
    public function stopWhatsApp(): void
    {
        $this->requireAbility('bookings.manage');

        app(WhatsAppConsentService::class)->stop($this->patient(), WhatsAppOptOutSource::CLINIC);

        $this->notice = __('patient.whatsapp.stopped_ok');
        $this->failed = false;
    }

    public function resumeWhatsApp(): void
    {
        $this->requireAbility('bookings.manage');

        app(WhatsAppConsentService::class)->resume($this->patient());

        $this->notice = __('patient.whatsapp.resumed_ok');
        $this->failed = false;
    }

    /** Lifts a block. No-shows before now stop counting. */
    public function allowOnlineBooking(): void
    {
        $this->requireAbility('bookings.manage');

        app(OnlineBookingService::class)->allow($this->patient());

        $this->notice = __('patient.online_booking.allowed_ok');
        $this->failed = false;
    }

    /** Blocks by hand — applies whether the clinic's automatic rule is on or not. */
    public function blockOnlineBooking(): void
    {
        $this->requireAbility('bookings.manage');

        app(OnlineBookingService::class)->block($this->patient());

        $this->notice = __('patient.online_booking.blocked_ok');
        $this->failed = false;
    }

    /** The secretary: that file on another number is this same patient. */
    public function linkFile(int $otherId): void
    {
        $this->requireAbility('bookings.manage');

        app(PatientLinks::class)->link($this->patient(), $this->otherFile($otherId), auth()->user());
        // Her record now reads both files: a ban may be reached at once.
        app(OnlineBookingService::class)->review($this->patient());

        $this->notice = __('reliability.match.linked_ok');
        $this->failed = false;
    }

    /** The secretary: a different person, or a link made by mistake. */
    public function separateFile(int $otherId): void
    {
        $this->requireAbility('bookings.manage');

        app(PatientLinks::class)->separate($this->patient(), $this->otherFile($otherId), auth()->user());

        $this->notice = __('reliability.match.separated_ok');
        $this->failed = false;
    }

    private function otherFile(int $otherId): Patient
    {
        try {
            return app(PatientSearchService::class)->find($this->clinic(), $otherId);
        } catch (ApiException) {
            abort(404);
        }
    }

    /**
     * Scoped through the service, so another clinic's patient is a 404 here
     * exactly as it is on the API.
     */
    private function patient(): Patient
    {
        try {
            return app(PatientSearchService::class)->find($this->clinic(), $this->patientId);
        } catch (ApiException) {
            abort(404);
        }
    }

    /**
     * @return Collection<int, Booking>
     */
    private function history(Patient $patient): Collection
    {
        return app(PatientSearchService::class)->history($patient);
    }
}
