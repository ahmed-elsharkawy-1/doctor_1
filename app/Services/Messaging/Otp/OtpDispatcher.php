<?php

namespace App\Services\Messaging\Otp;

use App\Enums\OtpChannel;
use App\Exceptions\WhatsAppApiException;
use App\Models\Clinic;
use App\Models\OtpSendAttempt;
use App\Models\PhoneVerification;
use Exception;
use Illuminate\Http\Client\ConnectionException;
use RuntimeException;

/**
 * Sends a code on a channel, falls back to the other one when that fails,
 * and records every try in `otp_send_attempts`.
 *
 * Any failure but a timeout falls back: an HTTP error, a refused connection,
 * a missing key, or one of Meta's codes (131000, 131005, 131008, 131026,
 * 132001…). Meta often reports
 * 131026 later, in a status webhook, so that one cannot fall back here; the
 * webhook marks the attempt failed (DeliveryReceipts) and the patient still
 * has the "send it by …" link.
 *
 * The code is never written down. A provider's error message has it replaced
 * before it is stored.
 */
class OtpDispatcher
{
    /** The row the last try wrote. */
    private ?OtpSendAttempt $last = null;

    public function __construct(private readonly OtpChannelResolver $resolver) {}

    /**
     * @throws Exception the last failure, when no channel took the code
     */
    public function send(
        Clinic $clinic,
        string $phone,
        string $code,
        string $reference,
        OtpChannel $channel,
        ?PhoneVerification $verification = null,
    ): OtpDelivery {
        try {
            $id = $this->attempt($clinic, $phone, $code, $reference, $channel, $verification);

            return new OtpDelivery($channel, false, $id);
        } catch (Exception $first) {
            // A timeout may still have delivered the code. Sending it again
            // on the other channel would mean two messages, two charges
            // against the hourly cap, and "we could not send on WhatsApp"
            // about a message that arrived.
            $other = $this->timedOut($first) ? null : $this->resolver->fallbackFor($channel);

            if ($other === null) {
                throw $first;
            }

            // The patient never sees this one, so it goes to the log.
            report($first);

            $id = $this->attempt($clinic, $phone, $code, $reference, $other, $verification, fallback: true);

            return new OtpDelivery($other, true, $id);
        }
    }

    /**
     * The admin's "send test code": one try on exactly that channel, no
     * fallback, no stored code. The attempt says what happened.
     */
    public function sendTest(OtpChannel $channel, string $phone): OtpSendAttempt
    {
        $length = (int) config('clinic.self_booking.otp.length');
        $code = str_pad((string) random_int(0, (10 ** $length) - 1), $length, '0', STR_PAD_LEFT);

        // ZADX keys its idempotency on the clinic id; a test has none.
        $clinic = new Clinic;

        try {
            $this->attempt($clinic, $phone, $code, 'test-'.bin2hex(random_bytes(8)), $channel, null, test: true);
        } catch (Exception) {
            // Recorded on the attempt, which is what the page shows.
        }

        return $this->last;
    }

    public function sender(OtpChannel $channel): OtpChannelSender
    {
        return match ($channel) {
            OtpChannel::SMS => app(SmsOtpSender::class),
            OtpChannel::WHATSAPP => app(WhatsAppOtpSender::class),
        };
    }

    private function attempt(
        Clinic $clinic,
        string $phone,
        string $code,
        string $reference,
        OtpChannel $channel,
        ?PhoneVerification $verification,
        bool $fallback = false,
        bool $test = false,
    ): ?string {
        $row = [
            'clinic_id' => $clinic->exists ? $clinic->id : null,
            'phone_verification_id' => $verification?->id,
            'phone' => $phone,
            'channel' => $channel,
            'fallback_used' => $fallback,
            'is_test' => $test,
        ];

        try {
            $id = $this->sender($channel)->send($clinic, $phone, $code, $reference);
        } catch (Exception $e) {
            $e = $this->withoutCode($e, $code);

            $this->last = OtpSendAttempt::create($row + [
                'status' => OtpSendAttempt::FAILED,
                'error_code' => $this->errorCode($e),
                'error' => mb_substr($e->getMessage(), 0, 500),
            ]);

            throw $e;
        }

        $this->last = OtpSendAttempt::create($row + [
            'status' => OtpSendAttempt::SENT,
            'provider_message_id' => $id,
        ]);

        return $id;
    }

    /**
     * The same failure with the code taken out of its message. A provider
     * may quote the parameter back ("Invalid parameter 4821"), and whatever
     * is thrown from here is reported to the log. Not chained: the original
     * would be logged as the previous exception.
     */
    private function withoutCode(Exception $e, string $code): Exception
    {
        if (! str_contains($e->getMessage(), $code)) {
            return $e;
        }

        $message = str_replace($code, '[code]', $e->getMessage());

        return $e instanceof WhatsAppApiException
            ? new WhatsAppApiException($message, $e->metaCode, $e->httpStatus)
            : new RuntimeException($message);
    }

    /**
     * The provider did not answer in time, as opposed to refusing or being
     * unreachable. cURL's error 28 is the timeout; a refused connection or
     * an unknown host never reached anyone, and may fall back.
     */
    private function timedOut(Exception $e): bool
    {
        return $e instanceof ConnectionException
            && (str_contains($e->getMessage(), 'cURL error 28') || stripos($e->getMessage(), 'timed out') !== false);
    }

    private function errorCode(Exception $e): ?string
    {
        if ($e instanceof WhatsAppApiException) {
            return (string) ($e->metaCode ?? $e->httpStatus ?? '') ?: null;
        }

        return null;
    }
}
