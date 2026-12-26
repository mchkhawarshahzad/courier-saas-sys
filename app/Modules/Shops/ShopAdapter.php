<?php

namespace App\Modules\Shops;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Http\PublicAddress;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shops\Models\Integration;
use App\Modules\Shops\Models\IntegrationOrder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What we need from a shop system. Orders are always asked for, also after a webhook, so an old or forged
 * message can never bring wrong content.
 */
abstract class ShopAdapter
{
    public const LABEL = '';

    /** @var array<string, array{0: string, 1: bool, 2: bool, 3?: string}> credential => label, secret, needed, hint */
    public const FIELDS = [];

    public const HAS_URL = true;

    /** Which settings make sense, with their usual values. @var array<string, string> */
    public const DEFAULTS = [];

    /** What the merchant has to do in the shop. @var list<string> */
    public const STEPS = [];

    /** Asked every few minutes for new orders. */
    public const POLLS = true;

    /** @return string the name of the shop, as a proof that the credentials work */
    abstract public function check(Integration $shop): string;

    /** Sets up webhooks, where the shop allows it. Called again after every change of the settings. */
    public function connect(Integration $shop): void {}

    public function disconnect(Integration $shop): void {}

    /**
     * Orders changed since then, oldest first. Each one:
     * external_id, number, status, ordered_at, currency, total, due (still to pay), method (of payment), paid, cancelled,
     * weight (kilograms or null), note, items [[name, quantity]], receiver (name, company, phone, email, line1, line2, city, state, postal_code, country).
     *
     * @return iterable<array<string, mixed>>
     */
    abstract public function orders(Integration $shop, Carbon $since): iterable;

    /** @return array<string, mixed>|null */
    abstract public function order(Integration $shop, string $id): ?array;

    /**
     * @return string|null the id of the order it is about; null when there is nothing to do
     *
     * @throws ShopError when it does not come from the shop
     */
    public function webhook(Integration $shop, Request $request): ?string
    {
        throw new ShopError('This kind of shop sends no webhooks.');
    }

    /** Booked: the shop gets the tracking number. */
    public function shipped(Integration $shop, IntegrationOrder $order, Shipment $shipment): void {}

    /** Delivered (and paid, if it was to be paid then) or returned. */
    public function finished(Integration $shop, IntegrationOrder $order, Shipment $shipment, string $result): void {}

    /** @return array<string, string> what the shop can be told or shown */
    protected function tracking(Integration $shop, Shipment $s): array
    {
        return ['number' => $s->tracking_no, 'url' => $shop->tenant->url('/track?n='.$s->tracking_no), 'company' => $shop->tenant->name];
    }

    protected function collects(Integration $shop, IntegrationOrder $order): bool
    {
        return ShopOrders::isCashOnDelivery($shop, $order->data ?? []);
    }

    /** @param  callable(PendingRequest): Response  $call */
    protected function call(Integration $shop, string $action, string $url, callable $call): Response
    {
        $started = hrtime(true);
        $status = $response = null;

        try {
            $response = $call(PublicAddress::http($url, 25)->acceptJson()->withUserAgent('Courier-Shops/1'));
            $status = $response->status();
            $error = match (true) {
                ! $response->successful() => new ShopError($this->problem($response), $status === 429 || $status >= 500, $status),
                // PHP shops may answer an inner error with status 200 and a page.
                $response->json() === null => new ShopError('The shop answered with something that is not data. Is the address right?', false, $status),
                default => null,
            };
        } catch (ConnectionException|RequestException $e) {
            $error = new ShopError(str_contains($e->getMessage(), 'timed out') ? 'The shop did not answer in time.' : 'No connection to the shop.', true);
        } catch (DomainRuleViolation $e) {
            $error = new ShopError($e->getMessage(), true);
        }

        $shop->log('out', $action, $error === null, $error?->getMessage(), [$status, (int) ((hrtime(true) - $started) / 1e6)]);

        return $error === null && $response !== null ? $response : throw $error ?? new ShopError('No answer.', true);
    }

    private function problem(Response $r): string
    {
        $said = is_array($r->json()) ? ($r->json('message') ?? $r->json('error_description') ?? $r->json('errors') ?? '') : '';
        $said = mb_substr(strip_tags(is_string($said) ? $said : (string) json_encode($said)), 0, 300);

        return "The shop answered with {$r->status()}".($said === '' ? '.' : ": {$said}");
    }

    /** @return array<array-key, mixed> */
    protected function json(Response $r): array
    {
        return is_array($json = $r->json()) ? $json : throw new ShopError('The shop answered with something that is not data. Is the address right?', false, $r->status());
    }

    protected function base(Integration $shop): string
    {
        return rtrim((string) $shop->store_url, '/');
    }

    /** Numbers of any form as plain text; the booking accepts four decimals. */
    protected static function amount(mixed $value): string
    {
        return is_numeric($value) ? number_format((float) $value, 4, '.', '') : '0.0000';
    }

    /** @return Collection<array-key, mixed> a list of a shop's answer */
    protected static function rows(mixed $list): Collection
    {
        return new Collection(is_array($list) ? $list : []);
    }

    protected static function kilos(float $value): ?string
    {
        return $value > 0 ? number_format(max(0.001, $value), 3, '.', '') : null;
    }

    /** Shops written in PHP keep text as HTML: Tea &amp;amp; Honey. */
    protected static function plain(mixed $text): ?string
    {
        return trim(html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: null;
    }

    /** @return string|null what is filled, joined */
    protected static function join(mixed ...$parts): ?string
    {
        return trim(implode(' ', array_filter(array_map(fn ($p) => trim((string) $p), $parts), fn ($p) => $p !== ''))) ?: null;
    }
}
