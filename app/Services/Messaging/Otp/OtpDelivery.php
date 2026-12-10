<?php

namespace App\Services\Messaging\Otp;

use App\Enums\OtpChannel;

/** Where a code actually went, after any fallback. */
final readonly class OtpDelivery
{
    public function __construct(
        public OtpChannel $channel,
        public bool $fellBack,
        public ?string $providerMessageId,
    ) {}
}
