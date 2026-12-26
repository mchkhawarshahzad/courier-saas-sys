<?php

namespace App\Modules\Messaging\Channels;

use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Sending;
use App\Tenancy\TenantContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Twilio's Programmable Messaging API. */
class SmsChannel implements Channel
{
    public function __construct(private readonly TenantContext $context) {}

    public function send(Message $message, array $settings): ?string
    {
        $from = (string) $settings['from'];
        $data = ['To' => $message->recipient, 'Body' => $message->body, ...(str_starts_with($from, 'MG') ? ['MessagingServiceSid' => $from] : ['From' => $from])];

        if ($message->exists) {
            // Twilio tells us later whether it arrived.
            $data['StatusCallback'] = $this->context->tenantOrFail()->url("/hooks/twilio/{$message->ulid}");
        }

        try {
            $response = Http::asForm()->withBasicAuth((string) $settings['sid'], (string) $settings['token'])->timeout(15)
                ->post('https://api.twilio.com/2010-04-01/Accounts/'.rawurlencode((string) $settings['sid']).'/Messages.json', $data);
        } catch (ConnectionException $e) {
            throw Sending::later('Twilio cannot be reached.');
        }

        if ($response->successful()) {
            return $response->json('sid');
        }

        $why = trim('Twilio '.$response->json('code').': '.($response->json('message') ?? $response->status()));

        throw $response->status() === 429 || $response->serverError() ? Sending::later($why) : Sending::never($why);
    }

    /** @param  array<string, mixed>  $fields */
    public static function signature(string $url, array $fields, string $token): string
    {
        ksort($fields);

        return base64_encode(hash_hmac('sha1', $url.implode('', array_map(fn ($k, $v) => $k.(is_scalar($v) ? $v : ''), array_keys($fields), $fields)), $token, true));
    }
}
