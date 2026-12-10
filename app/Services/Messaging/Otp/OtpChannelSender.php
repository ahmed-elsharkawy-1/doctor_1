<?php

namespace App\Services\Messaging\Otp;

use App\Enums\OtpChannel;
use App\Models\Clinic;

/**
 * One channel a verification code can go out on.
 *
 * Only sends. Making the code, storing its hash, expiry, attempts and checking
 * stay in PhoneVerificationService, which does not care about the channel.
 *
 * Named apart from App\Services\Messaging\OtpSender on purpose: that one is
 * the SMS provider (ZADX or the log), and SmsOtpSender wraps it unchanged.
 */
interface OtpChannelSender
{
    public function channel(): OtpChannel;

    /**
     * Sends the plain code. Throws when the provider refuses it.
     *
     * @return string|null the provider's message id (the wamid for WhatsApp)
     */
    public function send(Clinic $clinic, string $phone, string $code, string $reference): ?string;
}
