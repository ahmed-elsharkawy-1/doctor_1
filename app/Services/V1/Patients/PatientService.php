<?php

namespace App\Services\V1\Patients;

use App\Enums\ApiErrorCode;
use App\Enums\BookingStatus;
use App\Enums\PatientDetailChangeSource;
use App\Exceptions\ApiException;
use App\Models\Booking;
use App\Models\Clinic;
use App\Models\Patient;
use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PatientService
{
    /**
     * Patients are matched on normalised phone alone, never on name — a typo
     * in the name would otherwise create a duplicate record and split the
     * visit history (SPEC §5.3).
     */
    public function findByPhone(Clinic $clinic, PhoneNumber $phone): ?Patient
    {
        return $clinic->patients()->where('phone', $phone->e164)->first();
    }

    public function findById(Clinic $clinic, int $patientId): Patient
    {
        $patient = $clinic->patients()->whereKey($patientId)->first();

        if ($patient === null) {
            throw ApiException::make(
                ApiErrorCode::PATIENT_NOT_FOUND,
                __('patient.not_found'),
                http: 404,
            );
        }

        return $patient;
    }

    public function parsePhone(Clinic $clinic, string $input): PhoneNumber
    {
        try {
            return PhoneNumber::parse($input, $clinic->country_code);
        } catch (InvalidArgumentException) {
            throw ApiException::make(
                ApiErrorCode::INVALID_PHONE_NUMBER,
                __('patient.invalid_phone'),
                details: ['phone' => $input],
                http: 422,
            );
        }
    }

    /**
     * Reuses the existing record when the phone is known, so the ID code and
     * the visit history stay with the patient.
     */
    public function findOrCreate(
        Clinic $clinic,
        string $name,
        PhoneNumber $phone,
        ?int $age = null,
        bool $whatsappOptIn = true,
        bool $updateName = false,
    ): Patient {
        $patient = $this->findByPhone($clinic, $phone);

        if ($patient === null) {
            return $clinic->patients()->create([
                'name' => trim($name),
                'phone' => $phone->e164,
                'age' => $age,
                'whatsapp_opt_in_at' => $whatsappOptIn ? now() : null,
            ]);
        }

        // The code never changes, only the display name — and only when the
        // secretary confirmed she meant to correct it.
        if ($updateName && trim($name) !== '' && trim($name) !== $patient->name) {
            DB::transaction(function () use ($patient, $name): void {
                $this->recordChange($patient, trim($name), $patient->phone, PatientDetailChangeSource::BOOKING);
                $patient->update(['name' => trim($name)]);
            });
        }

        // A patient who predates the consent field, or who declined once and
        // is now agreeing, would otherwise never be reachable. Consent is only
        // ever granted here — revoking it is deliberate and belongs elsewhere
        // (WhatsAppConsentService). A patient who asked to stop stays stopped:
        // booking again is not asking for messages again.
        if ($whatsappOptIn && $patient->whatsapp_opt_in_at === null && $patient->whatsapp_opted_out_at === null) {
            $patient->update(['whatsapp_opt_in_at' => now()]);
        }

        return $patient;
    }

    /**
     * Corrects a patient's name and phone from their page.
     *
     * The phone is what we match patients on, so a number that already
     * belongs to someone else at this clinic is refused rather than merged:
     * two files joined by mistake cannot be pulled apart again. The ID code,
     * the person key and the visit history stay with the patient.
     */
    public function updateDetails(Clinic $clinic, Patient $patient, string $name, string $phoneInput, ?User $by = null): Patient
    {
        $phone = $this->parsePhone($clinic, $phoneInput);

        $owner = $this->findByPhone($clinic, $phone);

        if ($owner !== null && $owner->id !== $patient->id) {
            throw $this->phoneTaken($owner);
        }

        try {
            DB::transaction(function () use ($patient, $name, $phone, $by): void {
                $this->recordChange($patient, trim($name), $phone->e164, PatientDetailChangeSource::PATIENT_PAGE, $by);
                $patient->update([
                    'name' => trim($name),
                    'phone' => $phone->e164,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // Taken between the check and the save — another edit, or a
            // booking that created a patient with this number.
            $patient->refresh();

            throw $this->phoneTaken($this->findByPhone($clinic, $phone));
        }

        return $patient;
    }

    /**
     * Writes the before and after of a name or phone change, before the
     * patient row is updated. Nothing is written when neither changed; a
     * side that did not change stays null.
     */
    private function recordChange(
        Patient $patient,
        string $newName,
        ?string $newPhone,
        PatientDetailChangeSource $source,
        ?User $by = null,
    ): void {
        $nameChanged = $newName !== $patient->name;
        $phoneChanged = $newPhone !== $patient->phone;

        if (! $nameChanged && ! $phoneChanged) {
            return;
        }

        $patient->detailChanges()->create([
            'clinic_id' => $patient->clinic_id,
            'old_name' => $nameChanged ? $patient->name : null,
            'new_name' => $nameChanged ? $newName : null,
            'old_phone' => $phoneChanged ? $patient->phone : null,
            'new_phone' => $phoneChanged ? $newPhone : null,
            'source' => $source,
            // Booking has no account to pass along, but its caller is signed in.
            'changed_by' => $by?->id ?? auth()->id(),
        ]);
    }

    private function phoneTaken(?Patient $owner): ApiException
    {
        // Named when we can find who has it; a race that lost track of
        // them still refuses, just without a name to give.
        return ApiException::make(
            ApiErrorCode::DUPLICATE_PHONE,
            $owner === null
                ? __('patient.edit.phone_taken_unknown')
                : __('patient.edit.phone_taken', ['name' => $owner->name, 'code' => $owner->code]),
            details: $owner === null ? null : ['patient_id' => $owner->id, 'name' => $owner->name, 'code' => $owner->code],
            http: 422,
        );
    }

    /**
     * The patient's next visit still to come, if they have one — booked here
     * or on the public page.
     *
     * From the clinic day, not the calendar one: at 00:30 Monday's 01:00 is
     * still to come, and is still Monday's.
     */
    public function upcomingBooking(Clinic $clinic, Patient $patient): ?Booking
    {
        return $patient->bookings()
            ->with(['visitType'])
            ->upcoming($clinic->currentDay())
            ->orderBy('visit_date')
            ->orderBy('start_at')
            ->first();
    }

    /**
     * The visit the secretary is warned about before booking another: still
     * booked, and not yet begun.
     *
     * Narrower than upcomingBooking(): a patient already in the clinic, or a
     * slot earlier today nobody closed, is not a visit "still to come" — the
     * warning there would only be noise. Times are the clinic's wall clock.
     */
    public function visitStillToCome(Clinic $clinic, Patient $patient): ?Booking
    {
        $today = $clinic->currentDay()->toDateString();
        $now = Carbon::now($clinic->timezone)->format('Y-m-d H:i:s');

        return $patient->bookings()
            ->with(['visitType'])
            ->where('status', BookingStatus::BOOKED)
            ->whereDate('visit_date', '>=', $today)
            // A later day; or today with a time still ahead. A row with no
            // time today is an emergency already seen or on its way, not a
            // visit to come.
            ->where(fn ($query) => $query
                ->whereDate('visit_date', '>', $today)
                ->orWhere('start_at', '>=', $now))
            ->orderBy('visit_date')
            ->orderBy('start_at')
            ->first();
    }

    /**
     * The last visit type actually used, ignoring cancellations. Drives the
     * mismatch warning.
     */
    public function lastVisit(Patient $patient): ?Booking
    {
        return $patient->bookings()
            ->whereIn('status', BookingStatus::countsAsVisit())
            ->with('visitType')
            ->latest('start_at')
            ->first();
    }

    public function visitsCount(Patient $patient): int
    {
        return $patient->bookings()
            ->whereIn('status', BookingStatus::countsAsVisit())
            ->count();
    }

    /**
     * A returning patient is one who has been booked here before at all —
     * not only one who completed a visit. Someone booked yesterday and seen
     * today is still not a new patient.
     */
    public function isReturning(Patient $patient): bool
    {
        return $this->visitsCount($patient) > 0;
    }
}
