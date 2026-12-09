<?php

namespace App\Services\Results\V1\Booking;

use App\Models\Booking;
use App\Services\Results\ServiceResult;
use App\Support\PhoneNumber;
use App\Support\Wire;
use Illuminate\Support\Collection;

/**
 * A booking on the wire. Price appears only for callers with `prices.view`.
 */
final class BookingResult extends ServiceResult
{
    public function __construct(
        private readonly Booking $booking,
        private readonly bool $withPrice = false,
    ) {}

    public function toArray(): array
    {
        $booking = $this->booking;
        $patient = $booking->patient;
        $phone = $patient?->phone ? PhoneNumber::tryParse($patient->phone) : null;

        $body = [
            'id' => $booking->id,
            'status' => Wire::enum($booking->status, $booking->status->label()),
            // The patient's answer to the reminder. Null until she replies;
            // independent of `status`, which stays `booked` on a confirmation.
            // A confirmation the secretary took by phone keeps the value
            // `confirmed` and says so in `display`.
            'patient_response' => $booking->patient_response === null
                ? null
                : Wire::enum($booking->patient_response, $booking->patientResponseLabel()),
            'patient_responded_at' => $booking->patient_responded_at?->toAtomString(),
            // `whatsapp` (the patient tapped a button) or `clinic` (recorded
            // by hand after a call). Null while there is no answer.
            'patient_response_source' => $booking->patient_response_source === null
                ? null
                : Wire::enum($booking->patient_response_source, $booking->patient_response_source->label()),
            'reminder_status' => [
                'value' => $booking->reminderStatus(),
                'display' => __('app.queue.reminder.'.$booking->reminderStatus()),
            ],
            // Sent on the visit day at the clinic's own time — a second
            // reminder, tracked on its own.
            'daily_reminder_status' => [
                'value' => $booking->dailyReminderStatus(),
                'display' => __('app.queue.reminder.'.$booking->dailyReminderStatus()),
            ],
            'cancel_reason' => $booking->cancel_reason === null
                ? null
                : Wire::enum($booking->cancel_reason, $booking->cancel_reason->label()),
            'booking_kind' => Wire::enum($booking->booking_kind, $booking->booking_kind->label()),
            'patient_location' => $booking->patient_location === null
                ? null
                : Wire::enum($booking->patient_location, $booking->patient_location->label()),
            // Which door the booking came through. Informational: it drives a
            // badge and a filter, never a rule.
            'source' => Wire::enum($booking->source, $booking->source->label()),
            // The booking this one shares its slot with (smart overbooking),
            // set on the second of the two.
            'shares_slot_with' => $booking->shares_slot_with,
            'patient' => $patient === null ? null : [
                'id' => $patient->id,
                'code' => $patient->code,
                'name' => $patient->name,
                // Kept off the public booking page — a badge for the secretary.
                'online_booking_blocked' => $patient->online_booking_blocked_at !== null,
                // Full number: the queue card offers a call action.
                'phone' => Wire::phone($phone),
            ],
            'visit_type' => [
                'id' => $booking->visit_type_id,
                'name' => $booking->visitType?->name,
                // The snapshot, not the visit type's current value.
                'duration_minutes' => $booking->duration_minutes,
            ],
            'date' => Wire::date($booking->visit_date),
            // Scheduled. These never change once the booking is made — they
            // are what was promised, and the rest of the system snapshots
            // against them.
            'start_time' => $booking->start_at === null ? null : Wire::time($booking->start_at),
            'end_time' => $booking->end_at === null ? null : Wire::time($booking->end_at),
            // Booked under `date` but past midnight — 01:00 in Monday's
            // 19:00–03:00. Show it as "بعد منتصف الليل", not Monday morning.
            'after_midnight' => $booking->startsAfterMidnight(),

            // What actually happened, which is not always the same thing: a
            // clinic running ahead of itself may see a 5pm patient at 3pm.
            // Null until it does — `seen_to` stays null while the patient is
            // still with the doctor, so the pair is never half a fiction.
            'seen_from' => $booking->called_in_at === null ? null : Wire::time($booking->called_in_at),
            'seen_to' => $booking->completed_at === null ? null : Wire::time($booking->completed_at),
            'queue_entered_at' => $booking->queue_entered_at?->toAtomString(),
            'notes' => $booking->notes,
        ];

        if ($this->withPrice) {
            $body['price'] = Wire::money($booking->price);
        }

        return $body;
    }

    /**
     * @param  Collection<int, Booking>  $bookings
     * @return list<array<string, mixed>>
     */
    public static function collection(Collection $bookings, bool $withPrice = false): array
    {
        return $bookings
            ->map(fn (Booking $booking) => (new self($booking, $withPrice))->toArray())
            ->values()
            ->all();
    }
}
