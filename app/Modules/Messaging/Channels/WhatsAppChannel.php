<?php

namespace App\Modules\Messaging\Channels;

use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Sending;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Meta's WhatsApp Cloud API. A company may only write first with a template that Meta has approved:
 * its name is the subject of our text, and our placeholders in their order are its {{1}}, {{2}}, …
 */
class WhatsAppChannel implements Channel
{
    /** Limits and outages; everything else needs a person. */
    private const PASSING = [1, 2, 4, 80007, 130429, 131000, 131016, 131048, 131056, 133004, 133016];

    public function send(Message $message, array $settings): ?string
    {
        $values = array_map(fn (string $v) => ['type' => 'text', 'text' => preg_replace('/\s+/u', ' ', $v)], array_values($message->values ?? []));
        $template = ['name' => $message->subject, 'language' => ['code' => $message->locale], 'components' => $values === [] ? [] : [['type' => 'body', 'parameters' => $values]]];

        try {
            $response = Http::withToken((string) $settings['token'])->timeout(15)->post('https://graph.facebook.com/'.config('services.whatsapp.version').'/'.rawurlencode((string) $settings['number_id']).'/messages', [
                'messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => ltrim($message->recipient, '+'), 'type' => 'template', 'template' => $template,
            ]);
        } catch (ConnectionException) {
            throw Sending::later('WhatsApp cannot be reached.');
        }

        if ($response->successful()) {
            return $response->json('messages.0.id');
        }

        $code = (int) $response->json('error.code');
        $why = "WhatsApp {$code}: ".($response->json('error.error_data.details') ?? $response->json('error.message') ?? $response->status());

        throw $response->status() === 429 || $response->serverError() || in_array($code, self::PASSING, true) ? Sending::later($why) : Sending::never($why);
    }
}
