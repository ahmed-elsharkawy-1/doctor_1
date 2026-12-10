<?php

namespace App\Services\Messaging\Otp;

use App\Enums\OtpChannel;
use App\Models\OtpAlarm;
use App\Services\Settings\SystemSettings;

/**
 * Which channel the next verification code goes out on.
 *
 * The super admin sets four things on the system settings page: SMS on/off,
 * WhatsApp on/off, the active channel patients see, and the fallback. They
 * are read through SystemSettings, which caches them and clears that cache on
 * save, so a switch applies to the very next code.
 *
 * One override: while the outage alarm says SMS codes are not arriving and
 * WhatsApp is on, codes go by WhatsApp whatever the active channel is.
 */
class OtpChannelResolver
{
    public const ACTIVE = 'self_booking.otp.channels.active';

    public const SMS_ENABLED = 'self_booking.otp.channels.sms_enabled';

    public const WHATSAPP_ENABLED = 'self_booking.otp.channels.whatsapp_enabled';

    public const FALLBACK = 'self_booking.otp.channels.fallback';

    public function __construct(private readonly SystemSettings $settings) {}

    public function enabled(OtpChannel $channel): bool
    {
        return (bool) $this->settings->value(
            $channel === OtpChannel::SMS ? self::SMS_ENABLED : self::WHATSAPP_ENABLED,
        );
    }

    /**
     * The channel the admin picked. If that one is off (the page refuses to
     * save that, but .env could say it), the other one. With both off, SMS,
     * as before this setting existed.
     */
    public function active(): OtpChannel
    {
        $picked = OtpChannel::tryFrom((string) $this->settings->value(self::ACTIVE)) ?? OtpChannel::SMS;

        return match (true) {
            $this->enabled($picked) => $picked,
            $this->enabled($picked->other()) => $picked->other(),
            default => OtpChannel::SMS,
        };
    }

    /** Whether SMS is down by the alarm and codes are going by WhatsApp. */
    public function smsAlarmOverride(): bool
    {
        return $this->enabled(OtpChannel::WHATSAPP)
            && OtpAlarm::currentFor(OtpChannel::SMS) !== null;
    }

    /** Where the next code goes. */
    public function channel(): OtpChannel
    {
        return $this->smsAlarmOverride() ? OtpChannel::WHATSAPP : $this->active();
    }

    /**
     * The channels a patient may pick for their code: every channel the admin
     * turned on whose codes are not known to be failing, the one {@see
     * channel()} would use first. Always at least that one.
     *
     * @return list<OtpChannel>
     */
    public function choices(): array
    {
        $first = $this->channel();
        $other = $first->other();

        return $this->enabled($other) && OtpAlarm::currentFor($other) === null
            ? [$first, $other]
            : [$first];
    }

    /** The patient's pick when the admin allows it, otherwise the usual channel. */
    public function choose(?OtpChannel $wanted): OtpChannel
    {
        return $wanted !== null && in_array($wanted, $this->choices(), true)
            ? $wanted
            : $this->channel();
    }

    public function fallbackEnabled(): bool
    {
        return (bool) $this->settings->value(self::FALLBACK)
            && $this->enabled(OtpChannel::SMS)
            && $this->enabled(OtpChannel::WHATSAPP);
    }

    /**
     * The channel to try when sending on `$channel` failed, or the one a
     * patient may ask for instead. Null without the fallback, without both
     * channels on, or while the other channel's codes are known not to
     * arrive: offering SMS during an SMS outage would retire a WhatsApp
     * code that works for one that never comes.
     */
    public function fallbackFor(OtpChannel $channel): ?OtpChannel
    {
        $other = $channel->other();

        if (! $this->fallbackEnabled() || OtpAlarm::currentFor($other) !== null) {
            return null;
        }

        return $other;
    }
}
