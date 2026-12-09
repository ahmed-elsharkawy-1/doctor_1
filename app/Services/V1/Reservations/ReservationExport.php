<?php

namespace App\Services\V1\Reservations;

use App\Enums\BookingStatus;
use App\Enums\CancelReason;
use App\Models\Booking;
use App\Models\BookingLinkOpen;
use App\Models\BookingReview;
use App\Models\OutboundMessage;
use App\Models\WaitingListEntry;
use App\Services\V1\Messaging\WhatsAppMessagingService;
use App\Support\PersonKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * One row per reservation, for the product team's analysis of how patients
 * book, come, cancel and wait — the admin Reservations page and its CSV.
 *
 * Pseudonymous by design: a patient is their person key and their clinic's
 * patient code, never a name or a phone number, and no free text (notes,
 * review comments) leaves. Values are the raw enum values, so the file reads
 * the same in any language and filters cleanly. Times are as stored: the
 * clinic's wall clock.
 */
class ReservationExport
{
    /** The columns, in file order. */
    public const COLUMNS = [
        'reservation_id', 'clinic_id', 'clinic',
        'person_key', 'patient_code', 'patient_booking_number', 'patient_blocked_now',
        'visit_type', 'new_patient_visit_type', 'booking_kind', 'source', 'booked_by_account_id', 'referral', 'patient_location',
        'booked_at', 'visit_date', 'appointment_at', 'duration_minutes', 'price',
        'from_waiting_list', 'rebooked_from_reservation_id',
        'status', 'cancel_reason', 'cancelled_at', 'closed_by', 'closed_by_inferred', 'closed_at',
        'arrived_at', 'called_in_at', 'completed_at',
        'hours_booked_ahead', 'minutes_cancelled_before_appointment',
        'minutes_late', 'minutes_waiting', 'minutes_waited_past_appointment', 'visit_minutes',
        'confirmation_message', 'visit_guidelines_message', 'morning_reminder',
        'patient_reply', 'patient_reply_source', 'reply_recorded_by_account_id', 'patient_replied_at',
        'turn_alert', 'turn_alert_sent_at', 'delay_message',
        'tracking_link_first_opened_at', 'review_rating',
    ];

    /**
     * Everything a row needs, in one query: the patient, clinic and visit
     * type eagerly, and the per-booking facts from other tables as
     * subqueries, so a page or a file of thousands costs a handful of reads.
     */
    public function query(Builder $query): Builder
    {
        return $query
            ->select('bookings.*')
            ->with([
                'clinic:id,name',
                'patient:id,code,phone,person_key,online_booking_blocked_at',
                'visitType:id,name,is_new_patient_type',
            ])
            ->addSelect([
                'patient_booking_number' => Booking::query()
                    ->from('bookings as earlier')
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('earlier.patient_id', 'bookings.patient_id')
                    ->whereColumn('earlier.id', '<=', 'bookings.id'),
                'morning_reminder_status' => $this->messageStatus(WhatsAppMessagingService::DAILY_REMINDER_KEY),
                'confirmation_status' => $this->messageStatus(WhatsAppMessagingService::CONFIRMATION_KEY),
                'guidelines_status' => $this->messageStatus(WhatsAppMessagingService::VISIT_GUIDELINES_KEY),
                'turn_alert_status' => $this->messageStatus(WhatsAppMessagingService::REMINDER_KEY),
                'turn_alert_sent_at' => $this->messageStatus(WhatsAppMessagingService::REMINDER_KEY, 'sent_at'),
                'delay_status' => $this->messageStatus(WhatsAppMessagingService::DELAYED_KEY),
                'link_first_opened_at' => BookingLinkOpen::query()
                    ->select('opened_at')
                    ->whereColumn('booking_id', 'bookings.id')
                    ->limit(1),
                'review_rating' => BookingReview::query()
                    ->select('rating')
                    ->whereColumn('booking_id', 'bookings.id')
                    ->limit(1),
                'waiting_list_entries_count' => WaitingListEntry::query()
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('booking_id', 'bookings.id'),
                'rebooked_from_id' => Booking::query()
                    ->from('bookings as original')
                    ->select('original.id')
                    ->whereColumn('original.rebooked_booking_id', 'bookings.id')
                    ->limit(1),
            ]);
    }

    /**
     * @return array<string, string|int|float|null>
     */
    public function row(Booking $booking): array
    {
        $start = $booking->start_at;
        $closedAt = match ($booking->status) {
            BookingStatus::DONE => $booking->completed_at,
            BookingStatus::CANCELLED, BookingStatus::NO_SHOW => $booking->cancelled_at,
            default => null,
        };

        return [
            'reservation_id' => $booking->id,
            'clinic_id' => $booking->clinic_id,
            'clinic' => $booking->clinic?->name,
            'person_key' => self::personKey($booking),
            'patient_code' => $booking->patient?->code,
            'patient_booking_number' => (int) $booking->patient_booking_number,
            'patient_blocked_now' => $this->flag($booking->patient?->online_booking_blocked_at !== null),
            'visit_type' => $booking->visitType?->name,
            // The visit type is the new-patient one (كشف) — not "their first
            // visit", which is patient_booking_number = 1.
            'new_patient_visit_type' => $this->flag((bool) $booking->visitType?->is_new_patient_type),
            'booking_kind' => $booking->booking_kind?->value,
            'source' => $booking->source?->value,
            // The staff account, never its name: a number the team can group by.
            'booked_by_account_id' => $booking->created_by,
            'referral' => $booking->referral?->value,
            'patient_location' => $booking->patient_location?->value,
            'booked_at' => $this->time($booking->created_at),
            'visit_date' => $booking->visit_date?->toDateString(),
            'appointment_at' => $this->time($start),
            'duration_minutes' => $booking->duration_minutes,
            'price' => $booking->price,
            'from_waiting_list' => $this->flag((int) $booking->waiting_list_entries_count > 0),
            'rebooked_from_reservation_id' => $booking->rebooked_from_id,
            'status' => $booking->status->value,
            'cancel_reason' => $booking->cancel_reason?->value,
            // A cancellation's own time. A no-show's marking time, and the
            // night job closing an "incomplete" visit, are not cancellations:
            // those times are only in closed_at.
            'cancelled_at' => self::isCancellation($booking) ? $this->time($booking->cancelled_at) : null,
            'closed_by' => $booking->closed_by?->value,
            'closed_by_inferred' => $booking->closed_by === null ? null : $this->flag($booking->closed_by_inferred),
            'closed_at' => $this->time($closedAt),
            'arrived_at' => $this->time($booking->arrived_at),
            'called_in_at' => $this->time($booking->called_in_at),
            'completed_at' => $this->time($booking->completed_at),
            'hours_booked_ahead' => $start && $booking->created_at
                ? round($booking->created_at->diffInMinutes($start, false) / 60, 1)
                : null,
            'minutes_cancelled_before_appointment' => self::isCancellation($booking)
                ? self::minutes($booking->cancelled_at, $start)
                : null,
            'minutes_late' => self::minutes($start, $booking->arrived_at),
            'minutes_waiting' => self::minutes($booking->arrived_at, $booking->called_in_at),
            'minutes_waited_past_appointment' => self::waitedPastAppointment($booking),
            'visit_minutes' => self::minutes($booking->called_in_at, $booking->completed_at),
            'confirmation_message' => $booking->confirmation_status,
            'visit_guidelines_message' => $booking->guidelines_status,
            'morning_reminder' => $booking->morning_reminder_status,
            'patient_reply' => $booking->patient_response?->value,
            'patient_reply_source' => $booking->patient_response_source?->value,
            'reply_recorded_by_account_id' => $booking->patient_response_by,
            'patient_replied_at' => $this->time($booking->patient_responded_at),
            'turn_alert' => $booking->turn_alert_status,
            'turn_alert_sent_at' => $this->time($booking->turn_alert_sent_at === null ? null : Carbon::parse($booking->turn_alert_sent_at)),
            'delay_message' => $booking->delay_status,
            'tracking_link_first_opened_at' => $this->time($booking->link_first_opened_at === null ? null : Carbon::parse($booking->link_first_opened_at)),
            'review_rating' => $booking->review_rating,
        ];
    }

    /**
     * Every row of the query, in reservation order, without holding them all.
     *
     * @return iterable<array<string, string|int|float|null>>
     */
    public function rows(Builder $query): iterable
    {
        foreach ($this->query($query)->reorder()->lazyById(500, 'bookings.id', 'id') as $booking) {
            yield $this->row($booking);
        }
    }

    /**
     * A cell starting with =, +, - or @ would run as a formula in Excel, so
     * it is quoted as text. Negative numbers stay numbers.
     */
    public static function safeCell(string|int|float|null $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }

    /** The latest message of one kind for the booking: its status, or another column of it. */
    private function messageStatus(string $templateKey, string $column = 'status'): Builder
    {
        return OutboundMessage::query()
            ->select($column)
            ->whereColumn('booking_id', 'bookings.id')
            ->where('template_key', $templateKey)
            ->orderByDesc('id')
            ->limit(1);
    }

    /**
     * The patient's stored key — set once, so it never moves — or, for a
     * patient the backfill has not reached yet, the same key worked out.
     */
    public static function personKey(Booking $booking): ?string
    {
        return $booking->patient?->person_key ?? PersonKey::for($booking->patient?->phone);
    }

    /** Cancelled by someone — the patient or the clinic — not closed by the night job. */
    public static function isCancellation(Booking $booking): bool
    {
        return $booking->status === BookingStatus::CANCELLED
            && in_array($booking->cancel_reason, [CancelReason::PATIENT_CANCELLED, CancelReason::EMERGENCY, CancelReason::CLINIC], true);
    }

    /**
     * How long the clinic kept them waiting: from their appointment, or from
     * when they came if they came late, until they went in. Time a patient
     * chose to come early is theirs, not a wait; going in early is no wait.
     */
    public static function waitedPastAppointment(Booking $booking): ?int
    {
        if ($booking->arrived_at === null || $booking->called_in_at === null) {
            return null;
        }

        $from = $booking->start_at === null ? $booking->arrived_at : $booking->arrived_at->copy()->max($booking->start_at);

        return max(0, (int) self::minutes($from, $booking->called_in_at));
    }

    /** Whole minutes from one time to the next; negative when the second is earlier. */
    public static function minutes(?Carbon $from, ?Carbon $to): ?int
    {
        return $from === null || $to === null ? null : (int) round($from->diffInSeconds($to, false) / 60);
    }

    private function time(?Carbon $at): ?string
    {
        return $at?->format('Y-m-d H:i:s');
    }

    private function flag(bool $value): string
    {
        return $value ? 'yes' : 'no';
    }
}
