<?php

namespace App\Modules\Messaging\Channels;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Http\PublicAddress;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Models\PushSubscription;
use App\Modules\Messaging\Sending;
use App\Tenancy\TenantContext;
use Illuminate\Http\Client\ConnectionException;
use Minishlink\WebPush\ContentEncoding;
use Minishlink\WebPush\Encryption;
use Minishlink\WebPush\VAPID;

/** Web Push (RFC 8030, 8291, 8292): the browser's maker carries the message and cannot read it. */
class PushChannel implements Channel
{
    public function __construct(private readonly TenantContext $context) {}

    public function send(Message $message, array $settings): ?string
    {
        $tenant = $this->context->tenantOrFail();
        $payload = (string) json_encode(['title' => $message->subject, 'body' => mb_substr($message->body, 0, 300), 'url' => $message->url ? $tenant->url($message->url) : $tenant->url('/'), 'tag' => $message->ulid]);
        $reached = 0;
        $trouble = null;

        foreach (PushSubscription::query()->where('user_id', $message->user_id)->get() as $browser) {
            try {
                $status = $this->deliver($browser, $payload, $tenant->email);
                $status < 300 ? $reached++ : (in_array($status, [404, 410], true) ? $browser->delete() : $trouble = "Push service answered {$status}.");
            } catch (DomainRuleViolation|ConnectionException $e) {
                $trouble = $e->getMessage();
            }
        }

        // One browser is enough. Trying again would show it twice there.
        return match (true) {
            $reached > 0 => null,
            $trouble !== null => throw Sending::later($trouble),
            default => throw Sending::never(__('No browser wants push messages any more.')),
        };
    }

    private function deliver(PushSubscription $browser, string $payload, string $contact): int
    {
        $keys = VAPID::validate(['subject' => 'mailto:'.$contact, 'publicKey' => config('services.webpush.public'), 'privateKey' => config('services.webpush.private')]);
        $origin = parse_url($browser->endpoint, PHP_URL_SCHEME).'://'.parse_url($browser->endpoint, PHP_URL_HOST).(($port = parse_url($browser->endpoint, PHP_URL_PORT)) ? ":{$port}" : '');
        $signed = VAPID::getVapidHeaders($origin, $keys['subject'], $keys['publicKey'], $keys['privateKey'], ContentEncoding::aes128gcm);
        $secret = Encryption::encrypt(Encryption::padPayload($payload, 2000, ContentEncoding::aes128gcm), $browser->p256dh, $browser->auth, ContentEncoding::aes128gcm);
        $body = Encryption::getContentCodingHeader($secret['salt'], $secret['localPublicKey'], ContentEncoding::aes128gcm).$secret['cipherText'];

        return PublicAddress::http($browser->endpoint)->withHeaders(['TTL' => '86400', 'Urgency' => 'normal', 'Content-Encoding' => 'aes128gcm', 'Authorization' => $signed['Authorization']])
            ->withBody($body, 'application/octet-stream')->post($browser->endpoint)->status();
    }
}
