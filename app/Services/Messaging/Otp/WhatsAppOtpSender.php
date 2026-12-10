<?php

namespace App\Services\Messaging\Otp;

use App\Enums\OtpChannel;
use App\Models\Clinic;
use App\Models\MessageTemplate;
use App\Services\Messaging\LogOtpSender;
use App\Services\Messaging\MessageSender;

/**
 * Codes by the WhatsApp authentication template, through the same Cloud API
 * sender every other WhatsApp message uses.
 *
 * The template takes the code twice: as its one body parameter and as the
 * parameter of its copy-code URL button (index 0). Meta refuses the message
 * with 131008 without the button.
 *
 * While the WhatsApp driver is `log` (local work, tests), the code goes to
 * the log through LogOtpSender, which refuses to run in production. The log
 * WhatsApp driver would also write it out, as a template variable, without
 * that guard.
 */
class WhatsAppOtpSender implements OtpChannelSender
{
    public function channel(): OtpChannel
    {
        return OtpChannel::WHATSAPP;
    }

    public function send(Clinic $clinic, string $phone, string $code, string $reference): ?string
    {
        if (config('clinic.messaging.driver') !== 'cloud_api') {
            app(LogOtpSender::class)->send($clinic, $phone, $code, $reference);

            return null;
        }

        return app(MessageSender::class)->sendTemplate($phone, $this->template(), [$code], $code);
    }

    /**
     * Not a row in `message_templates`: that table is the clinics' own
     * messages, and this one is never edited or sent by a clinic.
     */
    private function template(): MessageTemplate
    {
        return new MessageTemplate([
            'key' => 'otp_activation',
            'category' => 'authentication',
            'provider_template_name' => (string) config('clinic.self_booking.otp.whatsapp_template'),
            'language_code' => (string) config('clinic.self_booking.otp.whatsapp_language', 'ar'),
        ]);
    }
}
