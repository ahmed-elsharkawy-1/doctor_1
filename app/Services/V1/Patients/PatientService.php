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
use App\Support\NameKey;
use App\Support\PersonKey;
use App\Support\PhoneNumber;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PatientService
{
    /**
     * The patient on file at this number: the one whose name matches when
     * several share it, otherwise the newest. A phone can hold several
     * patients (a mother and her children), so callers that must pick the
     * right one use atPhone() and ask.
     */
    public function findByPhone(Clinic $clinic, PhoneNumber $phone, ?string $name = null): ?Patient
    {
        return $this->pick($this->atPhone($clinic, $phone), $name);
    }

    /**
     * Every patient on file at this number, oldest first.
     *
     * @return Collection<int, Patient>
     */
    public function atPhone(Clinic $clinic, PhoneNumber|string $phone): Collection
    {
        return $clinic->patients()
            ->where('phone', $phone instanceof PhoneNumber ? $phone->e164 : $phone)
            ->orderBy('id')
            ->get();
    }

    /**
     * The one of these whose name is this name (normalised, NameKey, or as
     * typed), else the newest. Null for none.
     *
     * Matching a typed name against the files on the phone keeps a typo from
     * splitting a history (SPEC §5.3): «عزة» and «عزه» are one person.
     *
     * @param  Collection<int, Patient>  $patients
     */
    public function pick(Collection $patients, ?string $name): ?Patient
    {
        return $patients->first(fn (Patient $patient): bool => NameKey::same($patient->name, $name))
            ?? $patients->sortByDesc('id')->first();
    }

    /**
     * The patient a booking under this name and number is for. One patient on
     * the number is that patient, whatever the name (a typo, or a name to
     * correct with `update_patient_name`). Several and none of them named:
     * refused rather than guessed, so the caller picks one or says this is
     * somebody new (`new_patient`).
     */
    private function knownAt(Clinic $clinic, PhoneNumber $phone, string $name): ?Patient
    {
        $onPhone = $this->atPhone($clinic, $phone);
        $named = $onPhone->first(fn (Patient $patient): bool => NameKey::same($patient->name, $name));

        if ($named !== null || $onPhone->count() < 2) {
            return $named ?? $onPhone->first();
        }

        throw ApiException::make(
            ApiErrorCode::PATIENT_NOT_CHOSEN,
            __('patient.not_chosen'),
            details: ['patients' => $onPhone->map(fn (Patient $patient): array => [
                'id' => $patient->id,
                'code' => $patient->code,
                'name' => $patient->name,
            ])->values()->all()],
            http: 409,
        );
    }

    /** How many patients one phone may hold at this clinic: one unless the clinic shares numbers. */
    public function perPhoneCap(Clinic $clinic): int
    {
        if (! $clinic->shared_phones_enabled) {
            return 1;
        }

        $caps = config('clinic.self_booking.reliability.patients_per_phone');

        return max(1, (int) ($caps[$clinic->specialty?->slug] ?? $caps['default'] ?? 3));
    }

    /**
     * A patient the clinic does not know yet, on this number — the first on
     * it, or one more beside those already there (up to perPhoneCap()).
     *
     * A second person on a phone gets their own person key, and the phone's
     * WhatsApp stop: a «إيقاف» from the number covers everyone on it.
     */
    public function createAtPhone(Clinic $clinic, string $name, PhoneNumber $phone, ?int $age = null, bool $whatsappOptIn = true): Patient
    {
        // The phone is no longer unique, so nothing in the table stops a
        // double tap from making the same person twice. One create per number
        // at a time, and a name already on it is that patient.
        return $this->withPhoneLock($clinic, $phone, fn (): Patient => $this->createUnlocked($clinic, $name, $phone, $age, $whatsappOptIn));
    }

    /** @var array<string, true> phone locks this process holds now */
    private static array $heldPhoneLocks = [];

    /**
     * Runs the callback holding this number's lock: one change to who is on
     * a number at a time. Taken again inside itself, it simply runs.
     *
     * A caller that creates a patient inside a transaction takes it around
     * the whole transaction (BookingService::create), so the next one waits
     * until the new patient is committed and visible, not merely inserted.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function withPhoneLock(Clinic $clinic, PhoneNumber $phone, callable $callback): mixed
    {
        $key = $this->phoneLock($clinic, $phone);

        if (isset(self::$heldPhoneLocks[$key])) {
            return $callback();
        }

        return Cache::lock($key, $this->phoneLockSeconds())->block(5, function () use ($key, $callback): mixed {
            self::$heldPhoneLocks[$key] = true;

            try {
                return $callback();
            } finally {
                unset(self::$heldPhoneLocks[$key]);
            }
        });
    }

    /**
     * How long a phone lock lives: long enough for a booking that holds it
     * to wait for its day lock and then run under it, so it never lapses
     * before the booking is committed.
     */
    private function phoneLockSeconds(): int
    {
        return max(10, (int) config('clinic.locking.day_lock_wait_seconds') + (int) config('clinic.locking.day_lock_ttl_seconds') + 5);
    }

    private function createUnlocked(Clinic $clinic, string $name, PhoneNumber $phone, ?int $age, bool $whatsappOptIn): Patient
    {
        $already = $this->atPhone($clinic, $phone);
        $same = $already->first(fn (Patient $patient): bool => NameKey::same($patient->name, $name));

        if ($same !== null) {
            return $same;
        }

        if ($already->count() >= $this->perPhoneCap($clinic)) {
            throw ApiException::make(
                ApiErrorCode::PHONE_FULL,
                __('patient.phone_full', ['count' => $this->perPhoneCap($clinic)]),
                details: ['phone' => $phone->e164],
                http: 422,
            );
        }

        $stopped = $already->first(fn (Patient $patient): bool => $patient->whatsapp_opted_out_at !== null);

        $patient = $clinic->patients()->make([
            'name' => trim($name),
            'phone' => $phone->e164,
            'age' => $age,
            'whatsapp_opt_in_at' => $whatsappOptIn && $stopped === null ? now() : null,
            'whatsapp_opted_out_at' => $stopped?->whatsapp_opted_out_at,
            'whatsapp_opt_out_source' => $stopped?->whatsapp_opt_out_source,
        ]);

        // Not fillable, on purpose: set here, or the model falls back to the
        // phone's own key and the child shares the mother's.
        $patient->person_key = $this->personKeyFor($clinic, $phone, $name);

        $patient->save();

        return $patient;
    }

    /**
     * The phone's own key belongs to the first name it was ever given, at any
     * clinic; everyone else on the number gets a key from number and name. So
     * the mother keeps one key at every clinic, whoever of the family came to
     * a clinic first, and her child never shares it.
     */
    private function personKeyFor(Clinic $clinic, PhoneNumber $phone, string $name): ?string
    {
        $plain = PersonKey::for($phone->e164);
        $holders = Patient::query()->where('person_key', $plain)->get(['id', 'clinic_id', 'name']);

        $hers = $holders->contains(fn (Patient $holder): bool => NameKey::same($holder->name, $name));
        $takenHere = $holders->contains(fn (Patient $holder): bool => (int) $holder->clinic_id === (int) $clinic->id);

        if ($holders->isEmpty() || ($hers && ! $takenHere)) {
            return $plain;
        }

        return PersonKey::forShared($phone->e164, NameKey::for($name) ?? trim($name));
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
     * the visit history stay with the patient: the file whose name matches,
     * else the newest on the number. `$newPatient` says the caller knows it
     * is somebody else on the same phone (a child, a mother).
     */
    public function findOrCreate(
        Clinic $clinic,
        string $name,
        PhoneNumber $phone,
        ?int $age = null,
        bool $whatsappOptIn = true,
        bool $updateName = false,
        bool $newPatient = false,
    ): Patient {
        // Without shared numbers a known number books its patient, as it
        // always did, whatever the flag says.
        $newPatient = $newPatient && $clinic->shared_phones_enabled;
        $patient = $newPatient ? null : $this->knownAt($clinic, $phone, $name);

        if ($patient === null) {
            return $this->createAtPhone($clinic, $name, $phone, $age, $whatsappOptIn);
        }

        // The code never changes, only the display name — and only when the
        // secretary confirmed she meant to correct it.
        if ($updateName && trim($name) !== '' && trim($name) !== $patient->name) {
            DB::transaction(function () use ($patient, $name): void {
                $this->recordChange($patient, trim($name), $patient->phone, PatientDetailChangeSource::BOOKING);
                $patient->update(['name' => trim($name)]);
            });
        }

        if ($whatsappOptIn) {
            $this->grantWhatsAppConsent($patient);
        }

        return $patient;
    }

    /**
     * A patient who predates the consent field, or who declined once and is
     * now agreeing, would otherwise never be reachable. Consent is only ever
     * granted here — revoking it is deliberate and belongs elsewhere
     * (WhatsAppConsentService). A patient who asked to stop stays stopped:
     * booking again is not asking for messages again.
     */
    public function grantWhatsAppConsent(Patient $patient): void
    {
        if ($patient->whatsapp_opt_in_at === null && $patient->whatsapp_opted_out_at === null) {
            $patient->update(['whatsapp_opt_in_at' => now()]);
        }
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

        // The same lock a new patient on this number takes, so a booking
        // cannot slip somebody onto it between the check and the save.
        return $this->withPhoneLock($clinic, $phone, function () use ($clinic, $patient, $name, $phone, $by): Patient {
            // Moving a file onto a number somebody else is on is refused:
            // a second person on a phone comes from a booking, where she
            // is asked which of them she is. A file that keeps its own
            // number keeps the people already sharing it.
            $moving = $phone->e164 !== $patient->phone;
            $owner = $moving
                ? $this->atPhone($clinic, $phone)->first(fn (Patient $other): bool => $other->id !== $patient->id)
                : null;

            if ($owner !== null) {
                throw $this->phoneTaken($owner);
            }

            try {
                DB::transaction(function () use ($clinic, $patient, $name, $phone, $by, $moving): void {
                    $this->recordChange($patient, trim($name), $phone->e164, PatientDetailChangeSource::PATIENT_PAGE, $by);
                    $patient->update([
                        'name' => trim($name),
                        'phone' => $phone->e164,
                    ]);

                    // Anyone else on it now got there without the lock
                    // (an import, a console fix): refuse and roll back.
                    if ($moving && $this->atPhone($clinic, $phone)->contains(fn (Patient $other): bool => $other->id !== $patient->id)) {
                        throw $this->phoneTaken(null);
                    }
                });
            } catch (ApiException $e) {
                $patient->refresh();

                throw $e;
            }

            return $patient;
        });
    }

    private function phoneLock(Clinic $clinic, PhoneNumber $phone): string
    {
        return "patients:phone:{$clinic->id}:{$phone->e164}";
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
