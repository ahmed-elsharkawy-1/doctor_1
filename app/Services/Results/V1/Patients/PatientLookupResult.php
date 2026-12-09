<?php

namespace App\Services\Results\V1\Patients;

use App\Models\Booking;
use App\Models\Patient;
use App\Services\Results\ServiceResult;
use App\Support\PhoneNumber;
use App\Support\Wire;

final class PatientLookupResult extends ServiceResult
{
    public function __construct(
        private readonly PhoneNumber $phone,
        private readonly ?Patient $patient = null,
        private readonly int $visitsCount = 0,
        private readonly ?Booking $lastVisit = null,
        private readonly bool $nameConflict = false,
        private readonly bool $mismatchWarning = false,
        private readonly ?Booking $upcomingBooking = null,
        /** @var list<Patient> everyone on this number, oldest first */
        private readonly array $atPhone = [],
        private readonly bool $phoneFull = false,
    ) {}

    public static function notFound(PhoneNumber $phone): self
    {
        return new self($phone);
    }

    public function toArray(): array
    {
        if ($this->patient === null) {
            return [
                'found' => false,
                'phone' => Wire::phone($this->phone),
                'patient' => null,
                'is_returning' => false,
                'name_conflict' => false,
                'visit_type_mismatch' => false,
                'last_visit' => null,
                'upcoming_booking' => null,
                'patients' => [],
                'phone_full' => false,
            ];
        }

        return [
            'found' => true,
            'phone' => Wire::phone($this->phone),
            'patient' => [
                'id' => $this->patient->id,
                'code' => $this->patient->code,
                'name' => $this->patient->name,
                'visits_count' => $this->visitsCount,
                // Kept off the public booking page — a badge for the secretary.
                'online_booking_blocked' => $this->patient->online_booking_blocked_at !== null,
            ],
            // Everyone on this number: a phone can hold several patients (a
            // mother and her children). `patient` is the one whose name
            // matches the typed one, else the newest; with more than one
            // here, ask which — or send `new_patient: true` for somebody else.
            'patients' => array_map(fn (Patient $onPhone): array => [
                'id' => $onPhone->id,
                'code' => $onPhone->code,
                'name' => $onPhone->name,
            ], $this->atPhone),
            // No room for another patient on this number.
            'phone_full' => $this->phoneFull,
            'is_returning' => $this->visitsCount > 0,
            // The typed name differs from the one on file — offer to keep or
            // correct it before saving.
            'name_conflict' => $this->nameConflict,
            // A returning patient booked as a new concern (SPEC §4.3).
            'visit_type_mismatch' => $this->mismatchWarning,
            'last_visit' => $this->lastVisit === null ? null : [
                'date' => Wire::date($this->lastVisit->visit_date),
                'visit_type' => [
                    'id' => $this->lastVisit->visit_type_id,
                    'name' => $this->lastVisit->visitType?->name,
                ],
            ],
            // A visit still to come — warn before booking another. Booking
            // anyway is allowed; the secretary decides.
            'upcoming_booking' => $this->upcomingBooking === null ? null : [
                'id' => $this->upcomingBooking->id,
                'date' => Wire::date($this->upcomingBooking->visit_date),
                'start_time' => $this->upcomingBooking->start_at === null ? null : Wire::time($this->upcomingBooking->start_at),
                'after_midnight' => $this->upcomingBooking->startsAfterMidnight(),
                'visit_type' => [
                    'id' => $this->upcomingBooking->visit_type_id,
                    'name' => $this->upcomingBooking->visitType?->name,
                ],
                'source' => Wire::enum($this->upcomingBooking->source, $this->upcomingBooking->source->label()),
                'status' => Wire::enum($this->upcomingBooking->status, $this->upcomingBooking->status->label()),
            ],
        ];
    }
}
