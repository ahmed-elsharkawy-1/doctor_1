<?php

namespace App\Enums;

/**
 * How a verification code reaches the patient. The admin turns each one on or
 * off and picks the one patients see (OtpChannelResolver).
 */
enum OtpChannel: string
{
    case SMS = 'sms';
    case WHATSAPP = 'whatsapp';

    public function other(): self
    {
        return $this === self::SMS ? self::WHATSAPP : self::SMS;
    }

    /** The channel's name, for the patient page and the admin panel. */
    public function label(?string $locale = null): string
    {
        return __('booking.self_booking.channel_'.$this->value, [], $locale);
    }
}
