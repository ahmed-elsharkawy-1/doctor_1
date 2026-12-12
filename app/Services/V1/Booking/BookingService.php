<?php

namespace App\Services\V1\Booking;

use App\DTOs\V1\Booking\BookingData;
use App\Enums\ApiErrorCode;
use App\Enums\BookingKind;
use App\Enums\BookingSource;
use App\Enums\BookingStatus;
use App\Enums\PatientLocation;
use App\Events\SelfBookingReceived;
use App\Events\SlotsChanged;
use App\Exceptions\ApiException;
use App\Models\Booking;
use App\Models\Branch;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use App\Models\VisitType;
use App\Services\V1\Messaging\WhatsAppMessagingService;
use App\Services\V1\Patients\PatientService;
use App\Services\V1\WaitingList\WaitingListService;
use App\Support\PhoneNumber;
use Illuminate\Support\Carbon;

class BookingService
{
    public function __construct(
        private readonly PatientService $patients,
        private readonly WhatsAppMessagingService $messaging,
        private readonly SlotGuard $guard,
        private readonly ClinicDayLock $lock,
        private readonly SlotHoldService $holds,
        private readonly SlotAvailabilityService $slots,
        private readonly WaitingListService $waitingList,
        private readonly OnlineClosedDayService $onlineClosedDays,
    ) {}

    /**
     * @param  User|null  $actor  null when the patient booked themselves — there
     *                            is no account behind a public page, and
     *                            `created_by` is nullable for exactly that.
     */
    /**
     * @param  Branch|null  $branch  where the patient is booked (ELA-18): the
     *                               caller has already checked the account may
     *                               use it. The clinic's first branch when not
     *                               given, the only one before branches.
     */
    public function create(Clinic $clinic, BookingData $data, ?User $actor = null, ?Branch $branch = null): Booking
    {
        $branch ??= $clinic->firstBranch();
        $visitType = $this->activeVisitType($clinic, $data->visitTypeId);
        $startAt = $data->bookingKind === BookingKind::NORMAL
            ? $this->startAt($clinic, $data->date, (string) $data->startTime, $branch)
            : null;
        $doctor = $this->doctor($clinic);

        $phone = $data->phone === null ? null : $this->patients->parsePhone($clinic, $data->phone);

        $fromWaitingList = null;

        $work = function () use (
            $clinic, $data, $visitType, $startAt, $doctor, $actor, $phone, $branch, &$fromWaitingList
        ) {
            // Asked again under the lock: the secretary may have closed the day
            // to the website since the public page checked.
            if ($data->source === BookingSource::PATIENT_WEB) {
                $this->onlineClosedDays->assertOpen($clinic, $data->date, $branch);
            }

            $slot = null;

            if ($data->bookingKind === BookingKind::NORMAL) {
                // Asked with this caller's own hold, so the slot they have
                // been sitting on is free to them and to nobody else.
                $slot = $this->guard->ensureFree($clinic, $this->clinicDate($clinic, $data->date), $startAt, $visitType, holdToken: $data->holdToken, branch: $branch);
            } elseif (! $branch->is_active) {
                // An emergency skips the slot grid, but not the rule that a
                // deactivated branch takes no new booking (ELA-16).
                throw ApiException::make(ApiErrorCode::CLINIC_CLOSED_THAT_DAY, ClosedReason::BRANCH_INACTIVE->label(), details: ['reason' => ClosedReason::BRANCH_INACTIVE->value], http: 409);
            }

            $patient = $this->patientFor($clinic, $data, $phone);
            $now = Carbon::now($clinic->timezone);
            $minutes = $clinic->visitMinutesOn($this->clinicDate($clinic, $data->date), $visitType);
            $startsInsideClinic = $data->bookingKind === BookingKind::EMERGENCY
                && $data->patientLocation === PatientLocation::INSIDE_CLINIC;

            $booking = $clinic->bookings()->create([
                'branch_id' => $branch->id,
                'doctor_id' => $doctor->id,
                'patient_id' => $patient->id,
                'visit_type_id' => $visitType->id,
                'visit_date' => $this->clinicDate($clinic, $data->date)->toDateString(),
                'start_at' => $startAt,
                'end_at' => $startAt?->copy()->addMinutes($minutes),
                // Frozen at creation — a later price or duration change must
                // not rewrite this booking (SPEC §3.3).
                'duration_minutes' => $minutes,
                'price' => $visitType->price,
                'status' => $startsInsideClinic ? BookingStatus::ARRIVED : BookingStatus::BOOKED,
                'booking_kind' => $data->bookingKind,
                'patient_location' => $data->bookingKind === BookingKind::EMERGENCY ? $data->patientLocation : null,
                // Which door this came through. Never read from the request —
                // the caller decides (see BookingData::fromArray).
                'source' => $data->source,
                'referral' => $data->referral,
                'device_key' => $data->deviceKey,
                // A risky patient's slot taken a second time (overbooking).
                'shares_slot_with' => $slot?->sharesWith,
                'arrived_at' => $startsInsideClinic ? $now : null,
                'queue_entered_at' => $startsInsideClinic ? $now : null,
                'notes' => $data->notes,
                'created_by' => $actor?->id,
            ]);

            $this->linkRebooking($clinic, $data->rebookingForBookingId, $booking);

            // Booked: off the waiting list, whichever way the booking came.
            $fromWaitingList = $this->waitingList->settleForBooking($clinic, $booking, $data->waitingListEntryId);

            // The hold has done its job. Released inside the transaction so a
            // rolled-back booking never leaves its slot unguarded, and without
            // re-taking the day lock we are already inside.
            $this->holds->consume($data->holdToken);

            return $booking;
        };

        $claim = fn () => $this->claimingTheDay($clinic, $this->clinicDate($clinic, $data->date), $work);

        // A booking that may add a patient to a number holds that number's
        // lock until it commits: otherwise a second booking could look for
        // the patient before the first is committed and make them twice.
        $booking = $data->patientId === null && $phone !== null
            ? $this->patients->withPhoneLock($clinic, $phone, $claim)
            : $claim();

        // Sent here so every caller behaves the same: a booking taken on the
        // mobile app reaches the patient exactly as one taken on the web does,
        // with no button for anyone to forget. Deliberately outside the day
        // lock — a queued message must never outlive a rolled-back booking.
        // Booked from the waiting list, the patient gets that message
        // instead: it records the call that just took place.
        $fromWaitingList === null
            ? $this->messaging->sendConfirmation($clinic, $booking)
            : $this->messaging->sendWaitingListSlotBooked($clinic, $booking);

        // Outside the lock, for the same reason the message is: everyone
        // watching this day is about to re-read it, and none of them should
        // wait on us to do so.
        SlotsChanged::dispatch($clinic, $booking->visit_date->toDateString());

        // The secretary is not necessarily looking at the queue. The badge on
        // the card only works for somebody who already is.
        if ($booking->source === BookingSource::PATIENT_WEB) {
            SelfBookingReceived::dispatch($booking);
        }

        return $booking;
    }

    public function update(Clinic $clinic, int $bookingId, BookingData $data): Booking
    {
        $booking = $this->find($clinic, $bookingId);

        if (! $booking->isEditable()) {
            throw ApiException::make(
                ApiErrorCode::BOOKING_NOT_EDITABLE,
                __('booking.not_editable', ['status' => $booking->status->label()]),
                details: ['status' => $booking->status->value],
            );
        }

        $visitType = $this->activeVisitType($clinic, $data->visitTypeId);
        $startAt = $data->bookingKind === BookingKind::NORMAL
            ? $this->startAt($clinic, $data->date, (string) $data->startTime, $booking->branch)
            : null;
        $phone = $data->phone === null ? null : $this->patients->parsePhone($clinic, $data->phone);

        // Read before the write. A reschedule frees the day it left as surely
        // as it fills the one it lands on, and afterwards there is nothing
        // left on the row to say where it came from.
        $movedFrom = $booking->visit_date->toDateString();

        $updated = $this->claimingTheDay($clinic, $this->clinicDate($clinic, $data->date), function () use (
            $clinic, $booking, $data, $visitType, $startAt, $phone
        ) {
            // The booking must not collide with itself. An edit that keeps
            // its slot (a typo in the notes, a phone number) asks nothing of
            // the schedule: it already has the time, and a deactivated
            // branch's bookings carry on as usual (ELA-16).
            $keepsItsSlot = $booking->booking_kind === BookingKind::NORMAL
                && $data->bookingKind === BookingKind::NORMAL
                && $booking->visit_type_id === $visitType->id
                && $booking->visit_date->toDateString() === $this->clinicDate($clinic, $data->date)->toDateString()
                && $booking->start_at?->format('Y-m-d H:i') === $startAt?->format('Y-m-d H:i');

            // Keeps its pair when it keeps its slot; a new slot decides anew.
            $sharesWith = $keepsItsSlot ? $booking->shares_slot_with : null;

            if ($data->bookingKind === BookingKind::NORMAL && ! $keepsItsSlot) {
                // An edit stays at the booking's own branch (ELA-18).
                $sharesWith = $this->guard->ensureFree($clinic, $this->clinicDate($clinic, $data->date), $startAt, $visitType, $booking->id, $data->holdToken, $booking->branch)->sharesWith;
            }

            $patient = $this->patientFor($clinic, $data, $phone);
            $now = Carbon::now($clinic->timezone);
            $minutes = $clinic->visitMinutesOn($this->clinicDate($clinic, $data->date), $visitType);
            $startsInsideClinic = $booking->status === BookingStatus::BOOKED
                && $data->bookingKind === BookingKind::EMERGENCY
                && $data->patientLocation === PatientLocation::INSIDE_CLINIC;

            $this->holds->consume($data->holdToken);

            $booking->update([
                'patient_id' => $patient->id,
                'visit_type_id' => $visitType->id,
                'visit_date' => $this->clinicDate($clinic, $data->date)->toDateString(),
                'start_at' => $startAt,
                'end_at' => $startAt?->copy()->addMinutes($minutes),
                'duration_minutes' => $minutes,
                'price' => $visitType->price,
                'status' => $startsInsideClinic ? BookingStatus::ARRIVED : $booking->status,
                'booking_kind' => $data->bookingKind,
                'patient_location' => $data->bookingKind === BookingKind::EMERGENCY ? $data->patientLocation : null,
                'arrived_at' => $startsInsideClinic ? $now : $booking->arrived_at,
                'queue_entered_at' => $startsInsideClinic ? $now : $booking->queue_entered_at,
                'notes' => $data->notes,
                'shares_slot_with' => $sharesWith,
            ]);

            $booking->refresh();

            // Moved onto a day they were waiting for: booked now, so off that
            // day's list — no "no slot opened" for them when it closes.
            $this->waitingList->settleForBooking($clinic, $booking);

            return $booking;
        });

        foreach (array_unique([$movedFrom, $updated->visit_date->toDateString()]) as $date) {
            SlotsChanged::dispatch($clinic, $date);
        }

        return $updated;
    }

    public function find(Clinic $clinic, int $bookingId): Booking
    {
        $booking = $clinic->bookings()
            ->with(['patient', 'visitType', 'doctor', 'reminders'])
            ->whereKey($bookingId)
            ->first();

        // A team member reaches only the bookings of branches she works at,
        // as the calendar and queue show her (ELA-17/18). Another branch's
        // booking is "not found", never "forbidden". The doctor reaches all.
        $actor = request()->user();

        if ($booking !== null && $actor instanceof User && $actor->isSecretary()
            && ! $actor->accessibleBranches($clinic)->contains('id', $booking->branch_id)) {
            $booking = null;
        }

        if ($booking === null) {
            throw ApiException::make(
                ApiErrorCode::BOOKING_NOT_FOUND,
                __('booking.not_found'),
                http: 404,
            );
        }

        return $booking;
    }

    /**
     * Two tabs, or a double-tap, must not claim the same time.
     *
     * The key lives in ClinicDayLock because slot holds queue behind the same
     * one — see the note there on why there is only ever one copy of it.
     *
     * @template T
     *
     * @param  \Closure(): T  $callback
     * @return T
     */
    private function claimingTheDay(Clinic $clinic, Carbon $date, \Closure $callback): mixed
    {
        return $this->lock->claim($clinic, $date, $callback);
    }

    private function activeVisitType(Clinic $clinic, int $visitTypeId): VisitType
    {
        $visitType = $clinic->visitTypes()->whereKey($visitTypeId)->first();

        if ($visitType === null) {
            throw ApiException::make(
                ApiErrorCode::VISIT_TYPE_NOT_FOUND,
                __('settings.visit_type.not_found'),
                http: 404,
            );
        }

        if (! $visitType->is_active) {
            throw ApiException::make(
                ApiErrorCode::VISIT_TYPE_INACTIVE,
                __('booking.visit_type_inactive'),
            );
        }

        return $visitType;
    }

    private function patientFor(Clinic $clinic, BookingData $data, ?PhoneNumber $phone): Patient
    {
        if ($data->patientId !== null) {
            return $this->patients->findById($clinic, $data->patientId);
        }

        if ($phone === null || $data->patientName === null) {
            throw ApiException::make(
                ApiErrorCode::PATIENT_NOT_FOUND,
                __('patient.not_found'),
                http: 404,
            );
        }

        return $this->patients->findOrCreate(
            $clinic,
            (string) $data->patientName,
            $phone,
            $data->age,
            $data->whatsappOptIn,
            $data->updatePatientName,
            $data->newPatient,
        );
    }

    /**
     * Booked from the call list: point the postponed booking at its
     * replacement so the patient drops off the rebooking worklist (SPEC §4.5).
     */
    private function linkRebooking(Clinic $clinic, ?int $originalId, Booking $replacement): void
    {
        if ($originalId === null) {
            return;
        }

        $original = $clinic->bookings()->awaitingRebooking()->whereKey($originalId)->first();

        if ($original === null) {
            throw ApiException::make(
                ApiErrorCode::BOOKING_NOT_FOUND,
                __('booking.not_awaiting_rebooking'),
                http: 404,
            );
        }

        $original->update(['rebooked_booking_id' => $replacement->id]);
    }

    private function doctor(Clinic $clinic): Doctor
    {
        $doctor = $clinic->doctor;

        if ($doctor === null) {
            throw ApiException::make(
                ApiErrorCode::BOOKING_NOT_FOUND,
                __('booking.no_doctor'),
                http: 409,
            );
        }

        return $doctor;
    }

    private function startAt(Clinic $clinic, string $date, string $time, ?Branch $branch = null): Carbon
    {
        return $this->slots->startAt($clinic, $date, $time, $branch);
    }

    private function clinicDate(Clinic $clinic, string $date): Carbon
    {
        return Carbon::parse($date, $clinic->timezone)->startOfDay();
    }
}
