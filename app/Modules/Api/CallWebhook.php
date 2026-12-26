<?php

namespace App\Modules\Api;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Http\PublicAddress;
use App\Modules\Api\Models\WebhookDelivery;
use App\Modules\Api\Models\WebhookEndpoint;
use App\Modules\Api\Notifications\WebhookSwitchedOff;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\InteractsWithQueue;

/** One try to deliver one event. */
class CallWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Seconds until the next try: 1, 5 and 30 minutes, 2, 6, 12 and 24 hours. */
    public const WAITS = [60, 300, 1800, 7200, 21600, 43200, 86400];

    private const PATIENCE_DAYS = 3;

    public int $tries = 1;

    public int $timeout = 40;

    public function __construct(private readonly int $deliveryId, private readonly int $attempt)
    {
        $this->onQueue('integrations');
    }

    public function handle(): void
    {
        $mine = WebhookDelivery::query()->whereKey($this->deliveryId)->where('state', 'waiting')->where('attempts', $this->attempt)->update(['attempts' => $this->attempt + 1, 'next_at' => now()->addMinutes(10)]);
        $delivery = $mine === 1 ? WebhookDelivery::query()->with('endpoint')->find($this->deliveryId) : null;

        if ($delivery === null) {
            return;
        }

        if (! $delivery->endpoint->is_active) {
            $delivery->update(['state' => 'failed', 'next_at' => null, 'error' => 'The webhook is switched off.']);

            return;
        }

        [$status, $error, $took] = $this->call($delivery);

        if ($error === null) {
            $delivery->update(['state' => 'sent', 'status' => $status, 'error' => null, 'duration_ms' => $took, 'sent_at' => now(), 'next_at' => null]);
            WebhookEndpoint::query()->whereKey($delivery->endpoint_id)->whereNotNull('failing_since')->update(['failing_since' => null]);

            return;
        }

        $wait = self::WAITS[$this->attempt] ?? null;
        $delivery->update(['status' => $status, 'error' => mb_substr($error, 0, 300), 'duration_ms' => $took, ...($wait === null ? ['state' => 'failed', 'next_at' => null] : ['next_at' => now()->addSeconds($wait)])]);
        $this->failing($delivery->endpoint);

        if ($wait !== null) {
            self::dispatch($delivery->id, $this->attempt + 1)->delay($wait);
        }
    }

    /** @return array{0: ?int, 1: ?string, 2: int} status, what went wrong, milliseconds */
    private function call(WebhookDelivery $delivery): array
    {
        $started = hrtime(true);
        $endpoint = $delivery->endpoint;

        try {
            $response = PublicAddress::http($endpoint->url, most: 100_000)->withHeaders([
                'User-Agent' => 'Courier-Webhooks/1', 'X-Courier-Event' => $delivery->event, 'X-Courier-Delivery' => $delivery->ulid, 'X-Courier-Signature' => Webhooks::sign($delivery->payload, $endpoint->secret, now()->timestamp),
            ])->withBody($delivery->payload, 'application/json')->post($endpoint->url);
            $result = [$response->status(), $response->successful() ? null : "Answered with {$response->status()}."];
        } catch (ConnectionException|RequestException $e) {
            $result = [null, str_contains($e->getMessage(), 'timed out') ? 'No answer in time.' : 'No connection.'];
        } catch (DomainRuleViolation $e) {
            $result = [null, $e->getMessage()];
        }

        return [...$result, (int) ((hrtime(true) - $started) / 1e6)];
    }

    private function failing(WebhookEndpoint $endpoint): void
    {
        WebhookEndpoint::query()->whereKey($endpoint->id)->whereNull('failing_since')->update(['failing_since' => now()]);
        $off = WebhookEndpoint::query()->whereKey($endpoint->id)->where('is_active', true)->where('failing_since', '<', now()->subDays(self::PATIENCE_DAYS))->update(['is_active' => false]);

        if ($off === 1) {
            $endpoint->load('merchant');
            $endpoint->merchant->users()->people()->with('roles.permissions')->where('is_active', true)->whereNotNull('password')->get()->filter(fn ($u) => $u->hasPermission('portal.api'))->each(fn ($u) => $u->notify(new WebhookSwitchedOff($endpoint->url)));
        }
    }
}
