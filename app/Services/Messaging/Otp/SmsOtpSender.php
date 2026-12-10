<?php

namespace App\Services\Messaging\Otp;

use App\Enums\OtpChannel;
use App\Models\Clinic;
use App\Services\Messaging\OtpSender;

/**
 * Codes by SMS: the SMS driver already bound to OtpSender (ZADX, or the log
 * while testing), called exactly as before.
 */
class SmsOtpSender implements OtpChannelSender
{
    public function __construct(private readonly OtpSender $sms) {}

    public function channel(): OtpChannel
    {
        return OtpChannel::SMS;
    }

    public function send(Clinic $clinic, string $phone, string $code, string $reference): ?string
    {
        $this->sms->send($clinic, $phone, $code, $reference);

        // ZADX gives no message id we keep.
        return null;
    }
}
