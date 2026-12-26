<?php

namespace App\Modules\Carriers\Adapters;

use App\Modules\Carriers\CarrierAdapter;
use App\Modules\Carriers\Models\CarrierAccount;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;

/** A partner that runs this same platform, by its API. We are a merchant there. */
class Partner extends CarrierAdapter
{
    public const CASH = true;

    public const LABEL = 'Partner on this platform';

    public const FIELDS = ['address' => ['Address of the partner', false, true, 'For example https://partner.example'], 'key' => ['API key', true, true, 'The partner makes you a merchant. You make the key in their portal.']];

    public const CAN = ['rates', 'booking', 'label', 'tracking', 'cancellation', 'pickup'];

    public const REPEATS = true;

    /** What their API takes. Other fields would be refused. */
    private const BOOKING = ['order_ref', 'service', 'cod_amount', 'declared_value', 'instructions', 'pieces', 'sender', 'receiver', 'customs'];

    public function check(CarrierAccount $account): string
    {
        return (string) $this->ask($account, 'get', '/me')->json('data.merchant.name');
    }

    public function rates(CarrierAccount $account, array $parcel): array
    {
        return array_map(fn ($r) => ['service' => $r['service'], 'name' => $r['name'], 'total' => $r['total']['amount'], 'currency' => $r['total']['currency']], $this->ask($account, 'post', '/rates', array_intersect_key($parcel, array_flip(['pieces', 'cod_amount', 'declared_value', 'sender', 'receiver'])))->json('data'));
    }

    public function book(CarrierAccount $account, array $parcel, string $key): array
    {
        $s = $this->ask($account, 'post', '/shipments', array_intersect_key($parcel, array_flip(self::BOOKING)), $key)->json('data');

        return ['number' => $s['number'], 'status' => $s['status'], 'price' => ['amount' => $s['total']['amount'], 'currency' => $s['total']['currency']]];
    }

    public function label(CarrierAccount $account, string $number): string
    {
        return $this->ask($account, 'get', "/shipments/{$number}/label")->body();
    }

    public function track(CarrierAccount $account, string $number): array
    {
        $t = $this->ask($account, 'get', "/shipments/{$number}/tracking")->json('data');

        return ['status' => $t['status_label'], 'group' => $t['status_group'], 'events' => array_map(fn ($e) => ['at' => $e['at'], 'words' => $e['status_label'], 'group' => $e['status_group'], 'place' => $e['city']], $t['events'])];
    }

    public function cancel(CarrierAccount $account, string $number, string $reason, string $key): string
    {
        return (string) $this->ask($account, 'post', "/shipments/{$number}/cancel", ['reason' => $reason], $key)->json('data.status');
    }

    public function pickup(CarrierAccount $account, array $pickup, string $key): string
    {
        return (string) $this->ask($account, 'post', '/pickups', ['date' => $pickup['date'], 'parcels' => $pickup['parcels']], $key)->json('data.status');
    }

    /** @param  array<string, mixed>  $data */
    private function ask(CarrierAccount $account, string $method, string $path, array $data = [], ?string $key = null): Response
    {
        $url = rtrim($account->credentials['address'], '/').'/api/v1'.$path;

        return $this->call($url, fn ($http) => $http->withToken($account->credentials['key'])->withHeaders(['Idempotency-Key' => $key ?? (string) Str::uuid()])->{$method}($url, $data));
    }
}
