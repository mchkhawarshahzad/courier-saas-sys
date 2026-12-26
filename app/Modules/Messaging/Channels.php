<?php

namespace App\Modules\Messaging;

use App\Modules\Messaging\Channels\EmailChannel;
use App\Modules\Messaging\Channels\PushChannel;
use App\Modules\Messaging\Channels\SmsChannel;
use App\Modules\Messaging\Channels\WhatsAppChannel;
use App\Modules\Messaging\Models\MessageChannel;
use Illuminate\Support\Collection;

/** The ways of the current company, and what each needs. */
class Channels
{
    /** channel => field => [label, is secret, is required] */
    public const SETTINGS = [
        'email' => [
            'host' => ['Mail server', false, true], 'port' => ['Port', false, true], 'username' => ['User name', false, false], 'password' => ['Password', true, false], 'from' => ['Sender address', false, true],
        ],
        'sms' => ['sid' => ['Account SID', false, true], 'token' => ['Auth token', true, true], 'from' => ['Sender: a Twilio number, name or messaging service SID', false, true]],
        'whatsapp' => ['number_id' => ['Phone number ID', false, true], 'token' => ['Access token', true, true], 'secret' => ['App secret', true, true], 'verify' => ['Verify token for the webhook, any text you choose', true, true]],
    ];

    /** @var Collection<string, MessageChannel>|null */
    private ?Collection $own = null;

    public function own(string $channel): ?MessageChannel
    {
        $this->own ??= MessageChannel::query()->get()->toBase()->keyBy('channel');

        return $this->own->get($channel);
    }

    public function has(string $channel): bool
    {
        return match ($channel) {
            // Without a mail server of its own, a company sends through the platform's.
            'inbox', 'email' => true,
            'push' => filled(config('services.webpush.private')),
            default => (bool) $this->own($channel)?->is_active,
        };
    }

    public function sender(string $channel): Channels\Channel
    {
        return app(match ($channel) {
            'email' => EmailChannel::class,
            'sms' => SmsChannel::class,
            'whatsapp' => WhatsAppChannel::class,
            default => PushChannel::class,
        });
    }
}
