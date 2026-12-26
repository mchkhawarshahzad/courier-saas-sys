<?php

namespace App\Modules\Messaging;

use App\Modules\Messaging\Models\Message;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** One try to send one message. A failed try that may succeed later plans the next one itself. */
class SendMessage implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Seconds until the next try. */
    private const WAITS = [60, 300, 1800, 7200];

    /** A code is of no use after the rider has gone. */
    private const SHORT = [20, 60];

    public int $tries = 1;

    public int $timeout = 60;

    /** @param  array<string, string>  $secrets */
    public function __construct(private readonly int $messageId, private readonly int $attempt, private readonly array $secrets = [])
    {
        $this->onQueue('notifications');
    }

    public function handle(Channels $channels): void
    {
        // Counted before the work: of two workers with the same try only one goes on. If this one dies, the sweeper finds the row in ten minutes.
        $mine = Message::query()->whereKey($this->messageId)->where('state', 'waiting')->where('attempts', $this->attempt)->update(['attempts' => $this->attempt + 1, 'next_at' => now()->addMinutes(10)]);
        $message = $mine === 1 ? Message::query()->find($this->messageId) : null;

        if ($message === null) {
            return;
        }

        try {
            $id = $channels->sender($message->channel)->send($this->filled($message), $channels->own($message->channel)?->is_active ? $channels->own($message->channel)->settings : []);
            $message->update(['state' => 'sent', 'sent_at' => now(), 'next_at' => null, 'provider_id' => $id, 'error' => null]);
        } catch (Sending $e) {
            $wait = $e->again ? (($message->event === 'delivery.code' ? self::SHORT : self::WAITS)[$this->attempt] ?? null) : null;

            if ($wait === null) {
                $message->update(['state' => 'failed', 'next_at' => null, 'error' => $e->getMessage()]);

                return;
            }

            $message->update(['next_at' => now()->addSeconds($wait), 'error' => $e->getMessage()]);
            self::dispatch($message->id, $this->attempt + 1, $this->secrets)->delay($wait);
        }
    }

    /** The code is only in this copy, which is not saved. */
    private function filled(Message $message): Message
    {
        if ($message->event !== 'delivery.code') {
            return $message;
        }

        if ($this->secrets === []) {
            throw Sending::never(__('The code is no longer known. Send a new one.'));
        }

        $copy = $message->replicate(['state'])->forceFill(['ulid' => $message->ulid]);
        $copy->exists = true;

        return $copy->fill(['body' => EventCatalogue::fill($message->body, $this->secrets), 'values' => $message->values === null ? null : array_map(fn ($v) => EventCatalogue::fill($v, $this->secrets), $message->values)]);
    }
}
