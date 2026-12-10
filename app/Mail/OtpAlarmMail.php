<?php

namespace App\Mail;

use App\Enums\OtpChannel;
use App\Models\OtpAlarm;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Tells the platform's admins that verification codes stopped reaching
 * patients, or that they are reaching them again.
 *
 * Arabic, like the admin panel it points to.
 */
class OtpAlarmMail extends Mailable
{
    public function __construct(
        public readonly OtpAlarm $alarm,
        public readonly bool $recovered,
    ) {
        $this->locale('ar');
    }

    public function envelope(): Envelope
    {
        $key = match (true) {
            ! $this->recovered => 'otp_alarm.mail.subject',
            $this->alarm->closed_by !== null => 'otp_alarm.mail.closed_subject',
            default => 'otp_alarm.mail.recovered_subject',
        };

        return new Envelope(subject: __($key, ['channel' => $this->channel()->label('ar')], 'ar'));
    }

    /** Alarms from before channels existed were all SMS. */
    private function channel(): OtpChannel
    {
        return $this->alarm->channel ?? OtpChannel::SMS;
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.otp-alarm',
            with: [
                'alarm' => $this->alarm,
                'recovered' => $this->recovered,
                'channel' => $this->channel(),
                'closedBy' => $this->alarm->closed_by === null ? null : ($this->alarm->closedBy?->name ?? '—'),
                'settingsUrl' => url('/admin/system-settings'),
            ],
        );
    }
}
