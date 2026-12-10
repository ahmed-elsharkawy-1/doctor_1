<?php

namespace App\Services\Messaging;

use App\Exceptions\WhatsAppApiException;
use App\Models\MessageTemplate;
use App\Models\OutboundMessage;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Delivery through Meta's WhatsApp Cloud API.
 *
 * Meta renders the approved template itself; we send only its name, language
 * and parameters. `rendered_body` on the message stays our own copy for the
 * dashboard and for support — it is never what travels.
 *
 * Parameters are positional and the template's approved shape is the contract:
 * a wrong count is rejected whole, so the resolver that built them, not this
 * class, is where a mismatch belongs. Here we only post what it produced.
 */
class CloudApiMessageSender implements MessageSender
{
    public function send(OutboundMessage $message): void
    {
        $id = $message->type === 'text'
            ? $this->postText($this->recipient($message), (string) $message->rendered_body)
            : $this->post(
                $this->recipient($message),
                $this->template($message),
                $message->variables ?? [],
                $message->button_suffixes ?: $message->button_suffix,
            );

        $message->update([
            'status' => 'sent',
            'provider_message_id' => $id,
            'sent_at' => now(),
            'error' => null,
        ]);
    }

    public function sendText(string $to, string $body): ?string
    {
        $digits = preg_replace('/[^0-9]/', '', $to) ?? '';

        if ($digits === '') {
            throw new RuntimeException('There is no phone number to send this message to.');
        }

        return $this->postText($digits, $body);
    }

    public function sendTemplate(string $to, MessageTemplate $template, array $variables, ?string $buttonSuffix): ?string
    {
        $digits = preg_replace('/[^0-9]/', '', $to) ?? '';

        if ($digits === '') {
            throw new RuntimeException('There is no phone number to send this template to.');
        }

        return $this->post($digits, $template, $variables, $buttonSuffix);
    }

    /**
     * One template message to one number; Meta's message id back.
     *
     * @param  array<int, mixed>  $variables
     * @param  list<string>|string|null  $buttonSuffix  one path, or one per URL button in button order
     */
    private function post(string $to, MessageTemplate $template, array $variables, array|string|null $buttonSuffix): ?string
    {
        return $this->postPayload([
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'type' => 'template',
            'template' => array_filter([
                'name' => $template->providerName(),
                'language' => ['code' => $template->language_code ?: 'ar'],
                'components' => $this->components($variables, $buttonSuffix),
            ]),
        ]);
    }

    /**
     * A free-text message inside an open session.
     */
    private function postText(string $to, string $body): ?string
    {
        return $this->postPayload([
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'text',
            'text' => ['preview_url' => true, 'body' => $body],
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function postPayload(array $payload): ?string
    {
        $token = (string) config('services.whatsapp.token');
        $phoneNumberId = (string) config('services.whatsapp.phone_number_id');

        if ($token === '' || $phoneNumberId === '') {
            throw new RuntimeException(
                'WhatsApp Cloud API is selected but WHATSAPP_SYSTEM_USER_TOKEN '
                .'or WHATSAPP_PHONE_NUMBER_ID is not set.',
            );
        }

        $response = Http::withToken($token)
            ->acceptJson()
            ->timeout((int) config('services.whatsapp.timeout', 15))
            ->post($this->endpoint($phoneNumberId), $payload);

        if ($response->failed()) {
            // Meta's own words are far more useful than a status code — an
            // unapproved template and a malformed parameter both come back
            // as 400, and only the message tells them apart.
            $error = $response->json('error.message')
                ?? 'WhatsApp Cloud API returned HTTP '.$response->status().'.';

            $code = $response->json('error.code');

            throw new WhatsAppApiException(
                $error,
                is_numeric($code) ? (int) $code : null,
                $response->status(),
            );
        }

        return $response->json('messages.0.id');
    }

    /**
     * Meta wants the number in international form with no punctuation and no
     * leading plus. Patients are stored E.164, so this is the last step.
     */
    private function recipient(OutboundMessage $message): string
    {
        $phone = (string) $message->patient?->phone;
        $phone = preg_replace('/[^0-9]/', '', $phone) ?? '';

        if ($phone === '') {
            throw new RuntimeException(
                "Outbound message [{$message->id}] has no phone number to send to.",
            );
        }

        return $phone;
    }

    private function template(OutboundMessage $message): MessageTemplate
    {
        $template = MessageTemplate::where('key', $message->template_key)->first();

        if ($template === null) {
            throw new RuntimeException(
                "Message template [{$message->template_key}] no longer exists.",
            );
        }

        return $template;
    }

    /**
     * Body parameters and the dynamic URL buttons, in the shape Meta expects.
     *
     * A template with neither would send no components at all, so the array
     * is built up rather than assumed non-empty. Quick-reply buttons take no
     * parameter and so get no component.
     *
     * @param  array<int, mixed>  $variables
     * @param  list<string>|string|null  $buttonSuffix
     * @return list<array<string, mixed>>
     */
    private function components(array $variables, array|string|null $buttonSuffix): array
    {
        $components = [];

        if ($variables !== []) {
            $components[] = [
                'type' => 'body',
                'parameters' => array_map(
                    static fn ($value): array => ['type' => 'text', 'text' => (string) $value],
                    array_values($variables),
                ),
            ];
        }

        // Each path goes to the button at its own position: the rating
        // message's second button is index 1, not a second index 0.
        foreach (array_values((array) $buttonSuffix) as $index => $suffix) {
            if ((string) $suffix === '') {
                continue;
            }

            $components[] = [
                'type' => 'button',
                'sub_type' => 'url',
                'index' => (string) $index,
                'parameters' => [
                    ['type' => 'text', 'text' => (string) $suffix],
                ],
            ];
        }

        return $components;
    }

    private function endpoint(string $phoneNumberId): string
    {
        $version = (string) config('services.whatsapp.api_version', 'v25.0');

        return "https://graph.facebook.com/{$version}/{$phoneNumberId}/messages";
    }
}
