<?php

namespace App\Services\Messaging;

use App\Models\OtpSendAttempt;
use App\Models\OutboundMessage;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * What Meta tells us happened to a message after it accepted it.
 *
 * Sending only ever proved that Meta took the message. Whether it reached the
 * patient, was read, or was quietly dropped — for exceeding a marketing
 * frequency cap, say — arrives later on this path and nowhere else.
 */
class DeliveryReceipts
{
    /** Cache key prefix for an OTP receipt that arrived before its attempt. */
    private const PARKED = 'otp_receipt:';

    /**
     * Later states never lose to earlier ones. Meta does not promise callbacks
     * in order, and a `delivered` arriving after a `read` must not walk the
     * message backwards.
     *
     * `failed` sits top: whatever came before, a failure is the outcome.
     */
    private const RANK = [
        'queued' => 0,
        'sent' => 1,
        'delivered' => 2,
        'read' => 3,
        'failed' => 4,
    ];

    /**
     * @param  array<string, mixed>  $status  one entry of `value.statuses`
     */
    public function record(array $status): ?OutboundMessage
    {
        $wamid = $status['id'] ?? null;
        $state = $status['status'] ?? null;

        if (! is_string($wamid) || ! is_string($state) || ! isset(self::RANK[$state])) {
            return null;
        }

        $message = OutboundMessage::where('provider_message_id', $wamid)->first();

        // A receipt for something we never sent, or sent before this table
        // existed. Nothing to record, and nothing wrong. Or a verification
        // code, which lives in its own log.
        if ($message === null) {
            $this->recordOtp($wamid, $state, $status);

            return null;
        }

        if (self::RANK[$state] <= (self::RANK[$message->status] ?? 0)) {
            return $message;
        }

        $message->update($this->attributes($state, $status, $message));

        return $message->refresh();
    }

    /** A receipt that arrived before its OTP attempt was saved. */
    public function applyParkedOtp(string $wamid): void
    {
        $status = $this->locked($wamid, fn () => Cache::pull(self::PARKED.$wamid));

        if (is_array($status) && is_string($status['status'] ?? null) && isset(self::RANK[$status['status']])) {
            $this->recordOtp($wamid, $status['status'], $status);
        }
    }

    /**
     * Parking and taking a parked receipt, one at a time per message. Without
     * it two receipts parked together could overwrite each other, and the
     * sender could look for a receipt between the webhook's "no attempt yet"
     * and its parking, and miss it for good.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function locked(string $wamid, callable $work): mixed
    {
        try {
            return Cache::lock(self::PARKED.'lock:'.$wamid, 10)->block(5, $work);
        } catch (LockTimeoutException) {
            // Far better than dropping the receipt; the re-check after
            // parking still catches the usual case.
            return $work();
        }
    }

    /**
     * A verification code's later fate. Meta usually reports 131026
     * ("undeliverable") here rather than when the code was sent, so this is
     * where those failures reach the OTP log and the admin's numbers.
     *
     * @param  array<string, mixed>  $status
     */
    private function recordOtp(string $wamid, string $state, array $status): void
    {
        $attempt = OtpSendAttempt::where('provider_message_id', $wamid)->first();

        // Meta can call back before the sender has saved the attempt with
        // this wamid. Parked for a few minutes, and applied by the sender
        // right after it saves (applyParkedOtp). Most unknown wamids are
        // simply not ours, and expire unread. Only the most serious state is
        // kept, so a later "delivered" does not hide an earlier "failed".
        if ($attempt === null) {
            // Looked up again inside the lock: the sender saves the attempt
            // first and only then takes the lock to collect, so either the
            // attempt is visible here or the sender collects after this.
            $attempt = $this->locked($wamid, function () use ($wamid, $state, $status): ?OtpSendAttempt {
                $attempt = OtpSendAttempt::where('provider_message_id', $wamid)->first();

                if ($attempt !== null) {
                    return $attempt;
                }

                $parked = Cache::get(self::PARKED.$wamid);

                if (! is_array($parked) || self::RANK[$state] > (self::RANK[$parked['status'] ?? ''] ?? -1)) {
                    Cache::put(self::PARKED.$wamid, $status, now()->addMinutes(10));
                }

                return null;
            });

            if ($attempt === null) {
                return;
            }
        }

        if (self::RANK[$state] <= (self::RANK[$attempt->status] ?? 0)) {
            return;
        }

        $error = $status['errors'][0] ?? [];

        $attempt->update($state === 'failed'
            ? [
                'status' => OtpSendAttempt::FAILED,
                'error_code' => isset($error['code']) ? (string) $error['code'] : null,
                'error' => mb_substr($this->reason($status, maskCodes: true), 0, 500),
            ]
            : ['status' => $state]);
    }

    /**
     * @param  array<string, mixed>  $status
     * @return array<string, mixed>
     */
    private function attributes(string $state, array $status, OutboundMessage $message): array
    {
        $at = $this->timestamp($status);

        return match ($state) {
            'delivered' => ['status' => 'delivered', 'delivered_at' => $at],
            // A read message was delivered, whether or not that callback ever
            // arrived — Meta does not promise both, or either order.
            'read' => [
                'status' => 'read',
                'read_at' => $at,
                'delivered_at' => $message->delivered_at ?? $at,
            ],
            'failed' => ['status' => 'failed', 'error' => $this->reason($status)],
            default => ['status' => $state],
        };
    }

    /**
     * Meta sends seconds since the epoch as a string. Read on the app's clock,
     * as `sent_at` is written: left in UTC it is stored as UTC wall time and a
     * message looks delivered hours before it was sent.
     */
    private function timestamp(array $status): Carbon
    {
        $seconds = $status['timestamp'] ?? null;

        return is_numeric($seconds)
            ? Carbon::createFromTimestamp((int) $seconds, config('app.timezone'))
            : Carbon::now();
    }

    /**
     * Meta's own words. A dropped marketing message and an invalid number are
     * both "failed" and only the reason tells them apart.
     */
    private function reason(array $status, bool $maskCodes = false): string
    {
        $error = $status['errors'][0] ?? [];

        $words = array_filter([
            $error['title'] ?? null,
            $error['error_data']['details'] ?? $error['message'] ?? null,
        ], is_string(...));

        // For a verification code, Meta may quote the template parameter
        // back ("Parameter value 4821 is invalid"). The code is not known
        // here, only hashed, so every whole number of a code's length is
        // hidden. Meta's error code is kept: it is listed apart.
        if ($maskCodes) {
            $length = (int) config('clinic.self_booking.otp.length');
            $words = array_map(
                fn (string $text): string => (string) preg_replace('/(?<!\d)\d{'.$length.'}(?!\d)/', '[code]', $text),
                $words,
            );
        }

        return trim(implode(' — ', array_filter([$error['code'] ?? null, ...$words]))) ?: 'Delivery failed without a stated reason.';
    }
}
