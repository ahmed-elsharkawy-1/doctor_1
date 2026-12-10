<?php

namespace App\Services\V1\Messaging;

use App\Enums\ApiErrorCode;
use App\Enums\BookingStatus;
use App\Enums\CancelReason;
use App\Enums\ClosedBy;
use App\Enums\PatientResponse;
use App\Exceptions\ApiException;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Booking;
use App\Models\Branch;
use App\Models\Clinic;
use App\Models\MessageTemplate;
use App\Models\OutboundMessage;
use App\Models\Patient;
use App\Models\User;
use App\Models\WaitingListEntry;
use App\Support\PhoneNumber;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class WhatsAppMessagingService
{
    public function __construct(
        private readonly TemplatePayloadResolver $payloads = new TemplatePayloadResolver,
    ) {}

    /** The template sent to a patient when their booking is taken. */
    public const CONFIRMATION_KEY = 'booking_confirmed';

    /**
     * Sent right after the confirmation: arrive early, cancel early, expect
     * emergencies. Carries a quick-reply Cancel, answered like the reminder's.
     */
    public const VISIT_GUIDELINES_KEY = 'visit_guidelines';

    /**
     * How long the visit guidelines wait behind the confirmation. Two messages
     * queued together are not promised to arrive in order, and the
     * confirmation says the guidelines are "the next message".
     */
    public const VISIT_GUIDELINES_DELAY_SECONDS = 10;

    /** Sent once the visit is finished, inviting a review. */
    public const VISIT_COMPLETED_KEY = 'visit_completed';

    /**
     * The one broadcast that also does something: it cancels the day. With
     * WhatsApp off it still cancels, and only the message is dropped.
     */
    public const CANCELS_THE_DAY_KEY = 'day_cancelled';

    /** Sent to each patient an emergency delay moved, with their new time. */
    public const DELAYED_KEY = 'appointment_delayed';

    /**
     * The turn-approaching alert, sent shortly before the appointment by
     * clinic:send-reminders. The key is the pre-visit reminder's, which it
     * replaced, so a booking already reminded is not alerted again.
     */
    public const REMINDER_KEY = 'appointment_reminder';

    /**
     * Sent on the visit day at the clinic's reminder time, by
     * clinic:send-daily-reminders. Its own key so the two reminders
     * de-duplicate independently: a patient gets both, and never a repeat of
     * either.
     */
    public const DAILY_REMINDER_KEY = 'appointment_reminder_today';

    /** Sent when a patient joins a full day's waiting list, or is added to it. */
    public const WAITING_LIST_JOINED_KEY = 'waiting_list_joined';

    /** Sent when the day ends and the patient is still on its list. */
    public const WAITING_LIST_NO_SLOT_KEY = 'waiting_list_no_slot_opened';

    /**
     * Sent instead of the confirmation when the secretary books a patient
     * from the waiting list — the written record of the call.
     */
    public const WAITING_LIST_SLOT_BOOKED_KEY = 'waiting_list_slot_booked';

    /**
     * Operational news written by a super admin in the panel and sent to the
     * patients they pick. Not a broadcast: the clinic app never offers it.
     */
    public const ANNOUNCEMENT_KEY = 'clinic_announcement';

    /** Quick-reply button payloads on the reminder and the visit guidelines. */
    public const REPLY_CONFIRM = 'confirm_attendance';

    public const REPLY_CANCEL = 'cancel_booking';

    /** The free-text messages sent after a button, while the session is open. */
    public const REMINDER_CONFIRMED_KEY = 'appointment_reminder_confirmed';

    public const REMINDER_CANCELLED_KEY = 'appointment_reminder_cancelled';

    /** Cancel tapped inside the clinic's cutoff: refused, with the phone. */
    public const REMINDER_CANCEL_REFUSED_KEY = 'appointment_reminder_cancel_refused';

    /**
     * A reply that quotes no message, from a number with open visits for
     * several patients: nothing changed, they are asked to answer the
     * visit's own message.
     */
    public const REMINDER_WHICH_KEY = 'appointment_reminder_which';

    /** The free-text reply to a patient who sent «إيقاف». */
    public const OPT_OUT_REPLY_KEY = 'whatsapp_opt_out_reply';

    /**
     * What staff may send. Given a clinic with WhatsApp off, only the
     * cancellation — the rest would only be refused.
     *
     * @return Collection<int, MessageTemplate>
     */
    public function templates(?Clinic $clinic = null): Collection
    {
        return MessageTemplate::query()
            ->where('is_active', true)
            ->where('is_broadcast', true)
            ->when($clinic !== null && ! $clinic->sendsWhatsApp(), fn ($query) => $query->where('key', self::CANCELS_THE_DAY_KEY))
            ->orderBy('key')
            ->get();
    }

    /**
     * @param  list<int>|null  $bookingIds
     * @param  list<int>|null  $branchIds  the branches it may reach (ELA-22):
     *                                     a day, or ids, at any other branch
     *                                     are simply not among them. Null is
     *                                     the clinic's first branch, the only
     *                                     one before branches.
     * @return array<string, mixed> `cancelled_ids` is for the caller, not
     *                              the API: the bookings this call cancelled
     */
    public function broadcast(Clinic $clinic, string $templateKey, ?Carbon $date = null, ?array $bookingIds = null, ?array $branchIds = null): array
    {
        $date ??= $clinic->currentDay();
        $query = $clinic->bookings()
            ->whereIn('branch_id', $branchIds ?? [$clinic->firstBranchId()])
            ->with('patient')
            ->pending()
            ->orderBy('start_at');

        if ($bookingIds === null || $bookingIds === []) {
            $query->onDate($date->toDateString());
        } else {
            $query->whereKey($bookingIds);
        }

        return $this->sendForBookings($clinic, $templateKey, $query->get());
    }

    /**
     * One booking's message. A team member reaches only the bookings of the
     * branches she works at — another branch's is "not found", as
     * BookingService::find() has it — so the day's cancellation, which this
     * template also is, never reaches a branch she cannot see.
     */
    public function sendForBooking(Clinic $clinic, int $bookingId, string $templateKey, ?User $actor = null): array
    {
        $booking = $clinic->bookings()
            ->with('patient')
            ->whereKey($bookingId)
            ->first();

        if ($booking !== null && $actor !== null && $actor->isSecretary()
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

        return Arr::except($this->sendForBookings($clinic, $templateKey, collect([$booking])), 'cancelled_ids');
    }

    /**
     * @param  Collection<int, Booking>  $bookings
     * @return array<string, mixed>
     */
    private function sendForBookings(Clinic $clinic, string $templateKey, Collection $bookings): array
    {
        $template = $this->template($templateKey, broadcastOnly: true);
        $sending = $clinic->sendsWhatsApp();

        // Switched off by a super admin. A message on its own is refused
        // outright; the cancellation is the clinic's own business and goes
        // ahead, silently.
        if (! $sending && $template->key !== self::CANCELS_THE_DAY_KEY) {
            throw ApiException::make(
                ApiErrorCode::WHATSAPP_DISABLED,
                __('messages.whatsapp_disabled'),
                http: 409,
            );
        }

        // The cancellation and its messages stand or fall together, so a
        // failure half way never leaves a patient cancelled and untold; and
        // a second request at the same moment finds the bookings already
        // cancelled under the lock and sends nothing again.
        return DB::transaction(function () use ($clinic, $template, $bookings, $sending): array {
            $cancelled = 0;

            if ($template->key === self::CANCELS_THE_DAY_KEY) {
                $bookings = $this->cancelBookings($bookings);
                $cancelled = $bookings->count();
            }

            return $this->sendEach($clinic, $template, $bookings, $sending) + ['cancelled_count' => $cancelled, 'cancelled_ids' => $template->key === self::CANCELS_THE_DAY_KEY ? $bookings->pluck('id')->all() : []];
        });
    }

    /**
     * @param  Collection<int, Booking>  $bookings
     * @return array<string, mixed>
     */
    private function sendEach(Clinic $clinic, MessageTemplate $template, Collection $bookings, bool $sending): array
    {
        $messages = [];
        $skipped = [];

        foreach ($bookings as $booking) {
            if (! $sending) {
                $skipped[] = [
                    'booking_id' => $booking->id,
                    'patient_id' => $booking->patient?->id,
                    'reason' => 'whatsapp_disabled',
                ];

                continue;
            }

            $patient = $booking->patient;

            if ($patient === null || $patient->whatsapp_opt_in_at === null) {
                $skipped[] = [
                    'booking_id' => $booking->id,
                    'patient_id' => $patient?->id,
                    'reason' => 'whatsapp_not_opted_in',
                ];

                continue;
            }

            $message = $this->queue($clinic, $booking, $patient, $template);

            SendWhatsAppMessage::dispatch($message->id)->afterCommit();
            $messages[] = $message->id;
        }

        return [
            'template_key' => $template->key,
            'sent_count' => count($messages),
            'skipped_count' => count($skipped),
            'message_ids' => $messages,
            'skipped' => $skipped,
            'whatsapp_enabled' => $sending,
        ];
    }

    /**
     * @param  bool  $broadcastOnly  refuse per-booking templates, so a
     *                               confirmation can never be sent to a whole day
     */
    private function template(string $key, bool $broadcastOnly = false): MessageTemplate
    {
        $template = MessageTemplate::query()
            ->where('key', $key)
            ->where('is_active', true)
            ->when($broadcastOnly, fn ($query) => $query->where('is_broadcast', true))
            ->first();

        if ($template === null) {
            throw ApiException::make(
                ApiErrorCode::RESOURCE_NOT_FOUND,
                __('messages.not_found'),
                details: ['template_key' => $key],
                http: 404,
            );
        }

        return $template;
    }

    /**
     * The confirmation a patient gets when their booking is taken, carrying
     * the link to their tracking page — followed a moment later by the visit
     * guidelines, which the confirmation announces.
     *
     * Returns null when there is nothing to send — no patient, no opt-in, or
     * the clinic has not been given the template yet. A booking must never
     * fail because a message could not go out.
     */
    public function sendConfirmation(Clinic $clinic, Booking $booking): ?OutboundMessage
    {
        $confirmation = $this->sendForBookingUsing($clinic, $booking, self::CONFIRMATION_KEY);

        if ($confirmation !== null) {
            $this->sendVisitGuidelines($clinic, $booking);
        }

        return $confirmation;
    }

    /**
     * The guidelines, only ever behind a confirmation that went out. Not for
     * an emergency booking: it has no time to arrive ahead of, and its patient
     * is usually already at the clinic.
     */
    private function sendVisitGuidelines(Clinic $clinic, Booking $booking): ?OutboundMessage
    {
        if ($booking->start_at === null) {
            return null;
        }

        return $this->sendForBookingUsing(
            $clinic,
            $booking,
            self::VISIT_GUIDELINES_KEY,
            delaySeconds: self::VISIT_GUIDELINES_DELAY_SECONDS,
        );
    }

    /**
     * The thank-you that carries the review link, sent when the visit is
     * marked done. Same guarantees as the confirmation: silent when there is
     * nobody to reach, and never able to cost the status change.
     */
    public function sendVisitCompleted(Clinic $clinic, Booking $booking): ?OutboundMessage
    {
        return $this->sendForBookingUsing($clinic, $booking, self::VISIT_COMPLETED_KEY);
    }

    /**
     * The turn-approaching alert, sent shortly before the appointment with the
     * tracking button. Same guarantees as the rest of the per-booking
     * messages; deciding which bookings are due, and that none gets two, is
     * the command's job.
     */
    public function sendReminder(Clinic $clinic, Booking $booking): ?OutboundMessage
    {
        return $this->sendForBookingUsing($clinic, $booking, self::REMINDER_KEY);
    }

    /**
     * The reminder sent on the visit day at the clinic's configured time, with
     * the Confirm/Cancel buttons. Same guarantees; which bookings are due is
     * the command's job.
     */
    public function sendDailyReminder(Clinic $clinic, Booking $booking): ?OutboundMessage
    {
        return $this->sendForBookingUsing($clinic, $booking, self::DAILY_REMINDER_KEY);
    }

    /**
     * Booked from the waiting list. Same guarantees as the confirmation,
     * which it replaces.
     */
    public function sendWaitingListSlotBooked(Clinic $clinic, Booking $booking): ?OutboundMessage
    {
        return $this->sendForBookingUsing($clinic, $booking, self::WAITING_LIST_SLOT_BOOKED_KEY);
    }

    /**
     * The patient is on the list — and told plainly that it is not a booking.
     * Silent when there is nobody to reach, like every per-booking message:
     * joining must never fail because a message could not go out.
     */
    public function sendWaitingListJoined(Clinic $clinic, WaitingListEntry $entry): ?OutboundMessage
    {
        return $this->sendForWaitingListUsing($clinic, $entry, self::WAITING_LIST_JOINED_KEY);
    }

    /** The day ended with no slot for them, with a button to book another. */
    public function sendWaitingListNoSlot(Clinic $clinic, WaitingListEntry $entry): ?OutboundMessage
    {
        return $this->sendForWaitingListUsing($clinic, $entry, self::WAITING_LIST_NO_SLOT_KEY);
    }

    private function sendForWaitingListUsing(Clinic $clinic, WaitingListEntry $entry, string $templateKey): ?OutboundMessage
    {
        $patient = $entry->patient;

        if (! $clinic->sendsWhatsApp() || $patient === null || $patient->whatsapp_opt_in_at === null) {
            return null;
        }

        try {
            $template = $this->template($templateKey);
        } catch (ApiException) {
            return null;
        }

        $payload = $this->payloads->forWaitingList($template, $entry, $clinic);

        $message = OutboundMessage::create([
            'clinic_id' => $clinic->id,
            'patient_id' => $patient->id,
            'waiting_list_entry_id' => $entry->id,
            'template_key' => $template->key,
            'type' => 'template',
            'rendered_body' => $this->render($template, $payload->body),
            'variables' => $payload->body,
            'button_suffix' => $payload->buttonSuffix(),
            'button_suffixes' => $payload->extraButtons(),
            'status' => 'queued',
        ]);

        SendWhatsAppMessage::dispatch($message->id);

        return $message;
    }

    /**
     * The clinic announcement, one message per patient.
     *
     * Refused whole while the clinic's WhatsApp is off or the template is not
     * active — an operator pressing send should hear why nothing went, not
     * read "0 sent". Patients who never agreed to WhatsApp are skipped.
     *
     * `$branchOf` maps a patient to the branch they are booked at that day,
     * whose phone the message gives; `$namesBranch` puts that branch after
     * the doctor's name, for an announcement not sent to every branch
     * (ELA-22).
     *
     * @param  Collection<int, Patient>  $patients
     * @param  array<int, Branch>  $branchOf
     * @return array{sent_count: int, skipped_count: int, message_ids: list<int>}
     */
    public function sendAnnouncement(Clinic $clinic, Collection $patients, string $text, array $branchOf = [], bool $namesBranch = false): array
    {
        if (! $clinic->sendsWhatsApp()) {
            throw ApiException::make(
                ApiErrorCode::WHATSAPP_DISABLED,
                __('messages.whatsapp_disabled'),
                http: 409,
            );
        }

        $template = $this->template(self::ANNOUNCEMENT_KEY);
        $messages = [];
        $skipped = 0;

        foreach ($patients as $patient) {
            if ($patient->whatsapp_opt_in_at === null) {
                $skipped++;

                continue;
            }

            $payload = $this->payloads->forAnnouncement($clinic, $patient, $text, $branchOf[$patient->id] ?? null, $namesBranch);

            $message = OutboundMessage::create([
                'clinic_id' => $clinic->id,
                'patient_id' => $patient->id,
                'template_key' => $template->key,
                'type' => 'template',
                'rendered_body' => $this->render($template, $payload->body),
                'variables' => $payload->body,
                'status' => 'queued',
            ]);

            SendWhatsAppMessage::dispatch($message->id);
            $messages[] = $message->id;
        }

        return [
            'sent_count' => count($messages),
            'skipped_count' => $skipped,
            'message_ids' => $messages,
        ];
    }

    /**
     * The free text after the patient taps a reminder button. Not a template:
     * the tap opened WhatsApp's 24-hour session window, so free text is
     * allowed and carries no template cost.
     */
    public function sendReminderFollowUp(Clinic $clinic, Booking $booking, PatientResponse $response): ?OutboundMessage
    {
        $key = $response === PatientResponse::CONFIRMED
            ? self::REMINDER_CONFIRMED_KEY
            : self::REMINDER_CANCELLED_KEY;

        $body = $response === PatientResponse::CONFIRMED
            ? __('messages.reminder_follow_up.confirmed', ['link' => $booking->trackingUrl()])
            : __('messages.reminder_follow_up.cancelled', ['phone' => $this->clinicPhone($clinic, $booking)]);

        return $this->queueText($clinic, $booking, $key, $body);
    }

    /**
     * The free text after Cancel was tapped too close to the visit, by the
     * clinic's cutoff. Nothing was cancelled; the patient is told to call.
     */
    public function sendReminderCancelRefused(Clinic $clinic, Booking $booking): ?OutboundMessage
    {
        return $this->queueText($clinic, $booking, self::REMINDER_CANCEL_REFUSED_KEY, __(
            'messages.reminder_follow_up.cancel_refused',
            [
                'minutes' => __('messages.minutes', ['count' => $clinic->whatsAppCancelCutoffMinutes()]),
                'phone' => $this->clinicPhone($clinic, $booking),
            ],
        ));
    }

    /**
     * The free text after a reply that could be about more than one visit on
     * this number (a mother and her children). Nothing was changed.
     */
    public function sendReminderWhichOne(Clinic $clinic, Booking $booking): ?OutboundMessage
    {
        return $this->queueText($clinic, $booking, self::REMINDER_WHICH_KEY, __(
            'messages.reminder_follow_up.which_one',
            ['phone' => $this->clinicPhone($clinic, $booking)],
        ));
    }

    /**
     * The reply to a patient who sent «إيقاف»: their messages are stopped.
     *
     * Free text inside the conversation the patient just opened, so no
     * template is needed, and it is the last message they get. Sent whatever
     * the clinic's WhatsApp switch says: it answers the patient, it does not
     * start anything.
     */
    public function sendOptOutConfirmation(Patient $patient): OutboundMessage
    {
        $message = OutboundMessage::create([
            'clinic_id' => $patient->clinic_id,
            'patient_id' => $patient->id,
            'booking_id' => null,
            'template_key' => self::OPT_OUT_REPLY_KEY,
            'type' => 'text',
            'rendered_body' => __('patient.whatsapp.stopped_reply', [], 'ar'),
            'variables' => [],
            'status' => 'queued',
        ]);

        SendWhatsAppMessage::dispatch($message->id);

        return $message;
    }

    private function queueText(Clinic $clinic, Booking $booking, string $key, string $body): ?OutboundMessage
    {
        if (! $clinic->sendsWhatsApp()) {
            return null;
        }

        $patient = $booking->patient;

        if ($patient === null) {
            return null;
        }

        $message = OutboundMessage::create([
            'clinic_id' => $clinic->id,
            'patient_id' => $patient->id,
            'booking_id' => $booking->id,
            'template_key' => $key,
            'type' => 'text',
            'rendered_body' => $body,
            'variables' => [],
            'status' => 'queued',
        ]);

        SendWhatsAppMessage::dispatch($message->id);

        return $message;
    }

    /**
     * The number printed in the cancellation follow-up — normalised the same
     * way as the number in the approved templates.
     */
    /**
     * The number to call: the booking's branch's own, else the doctor's main
     * booking number (ELA-22).
     */
    private function clinicPhone(Clinic $clinic, ?Booking $booking = null): string
    {
        $branchPhone = $booking?->branch?->contactPhone()?->e164;

        if ($branchPhone !== null) {
            return $branchPhone;
        }

        $phone = $clinic->phone === null
            ? null
            : PhoneNumber::tryParse($clinic->phone, $clinic->country_code)?->e164;

        return $phone ?? $clinic->phone ?? __('messages.fallback.phone');
    }

    /**
     * Tells each patient a delay moved their new time.
     *
     * Never refuses: the times have already moved, and a message that cannot
     * go out is reported per booking instead. `template_not_ready` while the
     * template is switched off.
     *
     * @param  Collection<int, Booking>  $bookings
     * @param  array<int, int>  $minutesByBooking  how far each booking moved, by id — the message shows the old time beside the new
     * @return array{sent_count: int, skipped_count: int, message_ids: list<int>, skipped: list<array<string, mixed>>, whatsapp_enabled: bool}
     */
    public function sendDelayed(Clinic $clinic, Collection $bookings, array $minutesByBooking): array
    {
        $sending = $clinic->sendsWhatsApp();
        $template = MessageTemplate::query()
            ->where('key', self::DELAYED_KEY)
            ->where('is_active', true)
            ->first();
        $messages = [];
        $skipped = [];

        foreach ($bookings as $booking) {
            $patient = $booking->patient;

            $reason = match (true) {
                ! $sending => 'whatsapp_disabled',
                $template === null => 'template_not_ready',
                $patient === null || $patient->whatsapp_opt_in_at === null => 'whatsapp_not_opted_in',
                default => null,
            };

            if ($reason !== null) {
                $skipped[] = [
                    'booking_id' => $booking->id,
                    'patient_id' => $patient?->id,
                    'reason' => $reason,
                ];

                continue;
            }

            $message = $this->queue(
                $clinic,
                $booking,
                $patient,
                $template,
                $this->payloads->forDelay($booking, $clinic, (int) ($minutesByBooking[$booking->id] ?? 0)),
            );

            SendWhatsAppMessage::dispatch($message->id);
            $messages[] = $message->id;
        }

        return [
            'sent_count' => count($messages),
            'skipped_count' => count($skipped),
            'message_ids' => $messages,
            'skipped' => $skipped,
            'whatsapp_enabled' => $sending,
        ];
    }

    private function sendForBookingUsing(
        Clinic $clinic,
        Booking $booking,
        string $templateKey,
        int $delaySeconds = 0,
    ): ?OutboundMessage {
        // Off: nothing queued, and so nothing that could later read as sent.
        if (! $clinic->sendsWhatsApp()) {
            return null;
        }

        $patient = $booking->patient;

        if ($patient === null || $patient->whatsapp_opt_in_at === null) {
            return null;
        }

        try {
            $template = $this->template($templateKey);
        } catch (ApiException) {
            return null;
        }

        $message = $this->queue($clinic, $booking, $patient, $template);

        $delaySeconds > 0
            ? SendWhatsAppMessage::dispatch($message->id)->delay(now()->addSeconds($delaySeconds))
            : SendWhatsAppMessage::dispatch($message->id);

        return $message;
    }

    /**
     * Builds the row a queued message is, with everything the sender will need
     * frozen onto it: the parameters in the approved template's own order, and
     * the path its button points at.
     *
     * Frozen rather than recomputed at send time for the same reason
     * `rendered_body` always was — a message describes the booking as it stood
     * when it was queued.
     */
    private function queue(
        Clinic $clinic,
        Booking $booking,
        Patient $patient,
        MessageTemplate $template,
        ?TemplatePayload $payload = null,
    ): OutboundMessage {
        $payload ??= $this->payloads->for($template, $booking, $clinic);

        return OutboundMessage::create([
            'clinic_id' => $clinic->id,
            'patient_id' => $patient->id,
            'booking_id' => $booking->id,
            'template_key' => $template->key,
            'type' => 'template',
            'rendered_body' => $this->render($template, $payload->body),
            'variables' => $payload->body,
            'button_suffix' => $payload->buttonSuffix(),
            'button_suffixes' => $payload->extraButtons(),
            'status' => 'queued',
        ]);
    }

    /**
     * @param  list<string>  $variables
     */
    private function render(MessageTemplate $template, array $variables): string
    {
        $placeholders = [];

        foreach ($variables as $index => $value) {
            $placeholders['{{'.($index + 1).'}}'] = $value;
        }

        return strtr($template->body_ar, $placeholders);
    }

    /**
     * Cancels those of the bookings still pending, read again under a row
     * lock, and returns the ones this call cancelled.
     *
     * @param  Collection<int, Booking>  $bookings
     * @return Collection<int, Booking>
     */
    private function cancelBookings(Collection $bookings): Collection
    {
        $pending = Booking::query()
            ->whereKey($bookings->pluck('id')->all())
            ->whereIn('status', BookingStatus::pending())
            ->lockForUpdate()
            ->pluck('id')
            ->all();

        return $bookings
            ->filter(fn (Booking $booking) => in_array($booking->id, $pending, true))
            ->each(fn (Booking $booking) => $booking->update([
                'status' => BookingStatus::CANCELLED,
                'cancel_reason' => CancelReason::EMERGENCY,
                'cancelled_at' => now(),
                'closed_by' => ClosedBy::CLINIC,
            ]))
            ->values();
    }
}
