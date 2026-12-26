<?php

namespace App\Modules\Api;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Http\PublicAddress;
use App\Modules\Api\Http\Shape;
use App\Modules\Api\Models\WebhookDelivery;
use App\Modules\Api\Models\WebhookEndpoint;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\Settlement;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Models\ShipmentRequest;
use App\Modules\Messaging\Models\Happening;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\StatusMachine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Endpoints of merchants, and what is sent to them. */
class Webhooks
{
    public const PER_MERCHANT = 10;

    public function __construct(private readonly AuditLogger $audit, private readonly Shape $shape, private readonly StatusMachine $machine) {}

    /** @param  list<string>  $events */
    public function subscribe(User $actor, Merchant $merchant, string $url, array $events): WebhookEndpoint
    {
        PublicAddress::check($url);

        return DB::transaction(function () use ($actor, $merchant, $url, $events) {
            Merchant::query()->whereKey($merchant->id)->lockForUpdate()->firstOrFail();

            if (WebhookEndpoint::query()->where('merchant_id', $merchant->id)->count() >= self::PER_MERCHANT) {
                throw new DomainRuleViolation(__('You have :count webhooks. Remove one you no longer need.', ['count' => self::PER_MERCHANT]));
            }

            $endpoint = WebhookEndpoint::create(['merchant_id' => $merchant->id, 'url' => $url, 'events' => $this->known($events), 'secret' => 'whsec_'.Str::random(40), 'created_by' => $actor->id]);
            $this->audit->record('webhook.created', "Added the webhook {$url}", $endpoint);

            return $endpoint;
        }, attempts: 3);
    }

    /** @param  array{url?: string, events?: list<string>, is_active?: bool}  $data */
    public function change(WebhookEndpoint $endpoint, array $data): void
    {
        if (isset($data['url'])) {
            PublicAddress::check($data['url']);
        }

        if (isset($data['events'])) {
            $data['events'] = $this->known($data['events']);
        }

        // Switched on again, it gets three days to work.
        $endpoint->update([...$data, ...(($data['is_active'] ?? false) ? ['failing_since' => null] : [])]);
        $this->audit->record('webhook.updated', "Changed the webhook {$endpoint->url}", $endpoint);
    }

    public function newSecret(WebhookEndpoint $endpoint): string
    {
        $endpoint->update(['secret' => $secret = 'whsec_'.Str::random(40)]);
        $this->audit->record('webhook.secret', "New signing secret for the webhook {$endpoint->url}", $endpoint);

        return $secret;
    }

    public function remove(WebhookEndpoint $endpoint): void
    {
        DB::transaction(function () use ($endpoint) {
            $this->audit->record('webhook.removed', "Removed the webhook {$endpoint->url}", $endpoint);
            $endpoint->delete();
        });
    }

    /** To see whether it works. */
    public function ping(WebhookEndpoint $endpoint): WebhookDelivery
    {
        return $this->queue($endpoint, null, 'ping', (string) Str::ulid(), now(), ['message' => 'It works.']);
    }

    public function again(WebhookDelivery $delivery): void
    {
        if ($delivery->state === 'waiting') {
            throw new DomainRuleViolation(__('This is still being sent.'));
        }

        $delivery->update(['state' => 'waiting', 'attempts' => 0, 'next_at' => now()->addMinutes(10)]);
        CallWebhook::dispatch($delivery->id, 0)->afterCommit();
    }

    /** @param  Collection<int, Happening>  $happenings */
    public function write(Collection $happenings): void
    {
        $endpoints = WebhookEndpoint::query()->where('is_active', true)->whereIn('merchant_id', $happenings->pluck('merchant_id')->filter()->unique()->all())->get()->groupBy('merchant_id');

        foreach ($endpoints->isEmpty() ? [] : $happenings as $h) {
            $listening = $endpoints->get($h->merchant_id)?->filter(fn (WebhookEndpoint $e) => in_array($h->kind, $e->events, true)) ?? collect();
            $data = $listening->isEmpty() ? null : $this->data($h);

            foreach ($data === null ? [] : $listening as $endpoint) {
                $this->queue($endpoint, $h, $h->kind, $h->ulid, $h->created_at, $data);
            }
        }
    }

    /** @param  array<string, mixed>  $data */
    private function queue(WebhookEndpoint $endpoint, ?Happening $h, string $event, string $id, Carbon $at, array $data): WebhookDelivery
    {
        $delivery = WebhookDelivery::query()->createOrFirst(
            ['endpoint_id' => $endpoint->id, 'happening_id' => $h?->id],
            ['event' => $event, 'next_at' => now()->addMinutes(10), 'payload' => (string) json_encode(['id' => $id, 'type' => $event, 'created_at' => Shape::time($at), 'data' => $data], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)],
        );

        if ($delivery->wasRecentlyCreated) {
            DB::afterCommit(fn () => CallWebhook::dispatch($delivery->id, 0));
        }

        return $delivery;
    }

    /** @return array<string, mixed>|null */
    private function data(Happening $h): ?array
    {
        if (str_starts_with($h->kind, 'shipment.')) {
            $s = Shipment::query()->find($h->subject_id);

            // The status of that moment; the shipment may have moved on.
            return $s === null ? null : [
                'number' => $s->tracking_no, 'order_ref' => $s->order_ref, 'status' => $h->data['status'], 'status_label' => $this->machine->statuses()[$h->data['status']]->label ?? $h->data['status'],
                'status_group' => $h->data['group'], 'at' => Shape::time(Carbon::createFromTimestamp($h->data['at'])), 'city' => $h->data['city'] ?? null, 'cash_on_delivery' => Shape::money($s->money('cod_amount')),
            ];
        }

        return match ($h->kind) {
            'request.answered' => ($r = ShipmentRequest::query()->with('shipments', 'address')->find($h->subject_id)) ? $this->shape->request($r) : null,
            'settlement.completed' => ($s = Settlement::query()->find($h->subject_id)) ? $this->shape->settlement($s) : null,
            'invoice.issued' => ($i = Invoice::query()->find($h->subject_id)) ? $this->shape->invoice($i) : null,
            'payment.received' => ($p = Payment::query()->find($h->subject_id)) ? ['number' => $p->number, 'received_on' => $p->received_on->toDateString(), 'method' => $p->method, 'amount' => Shape::money($p->money('amount'))] : null,
            default => null,
        };
    }

    /**
     * @param  list<string>  $events
     * @return list<string>
     */
    private function known(array $events): array
    {
        $events = array_values(array_intersect(array_keys(Happening::KINDS), $events));

        return $events !== [] ? $events : throw new DomainRuleViolation(__('Choose at least one event.'));
    }

    public static function sign(string $body, string $secret, int $time): string
    {
        return "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", $secret);
    }
}
