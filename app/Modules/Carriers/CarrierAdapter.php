<?php

namespace App\Modules\Carriers;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Http\PublicAddress;
use App\Modules\Carriers\Models\CarrierAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;

/**
 * Another company that carries parcels for us. A carrier is one class that names its credentials and what it can do.
 * What it cannot do it does not pretend: the methods here refuse, and only an answer of the carrier becomes a result.
 */
abstract class CarrierAdapter
{
    public const LABEL = '';

    /** @var array<string, array{0: string, 1: bool, 2: bool, 3?: string, 4?: array<string, string>}> credential => label, secret, needed, hint, choices */
    public const FIELDS = [];

    /** Of: rates, booking, label, tracking, cancellation, pickup. @var list<string> */
    public const CAN = [];

    /** Written after the description of the carrier, but not yet tried with it. */
    public const UNTRIED = false;

    /** Whether it can collect money from the receiver for us. */
    public const CASH = false;

    /** Whether a booking can be asked for again with the same key without booking twice. */
    public const REPEATS = false;

    /** @return string the name of the account at the carrier, as a proof that the credentials work */
    abstract public function check(CarrierAccount $account): string;

    /**
     * @param  array<string, mixed>  $parcel  receiver, sender, pieces, cod_amount
     * @return list<array{service: string, name: string, total: string, currency: string}>
     */
    public function rates(CarrierAccount $account, array $parcel): array
    {
        $this->cannot('rates');
    }

    /**
     * @param  array<string, mixed>  $parcel  as for rates, with service and order_ref
     * @param  string  $key  the same for the same parcel, so a repeated call books once
     * @return array{number: string, status: string, price?: array{amount: string, currency: string}, label?: string} the price only when the carrier names it, the label (a PDF) when it comes only now
     */
    public function book(CarrierAccount $account, array $parcel, string $key): array
    {
        $this->cannot('booking');
    }

    /** @return string a PDF */
    public function label(CarrierAccount $account, string $number): string
    {
        $this->cannot('label');
    }

    /**
     * The group of an event is one of CarrierProgress::GROUPS, cancelled, lost, damaged, booked, or null when the word is not known.
     *
     * @return array{status: string, group: string|null, events: list<array{at: string, words: string, group: string|null, place: string|null, recipient?: string|null}>}
     */
    public function track(CarrierAccount $account, string $number): array
    {
        $this->cannot('tracking');
    }

    /** @return string open, accepted or declined */
    public function cancel(CarrierAccount $account, string $number, string $reason, string $key): string
    {
        $this->cannot('cancellation');
    }

    /** @param  array{date: string, parcels: int, shipments: list<string>, lots: list<array{service: string, country: string, shipments: int, parcels: int, weight: float}>, waiting: list<array{number: string, service: string, country: string, pieces: list<array<string, mixed>>}>, from: array<string, string>}  $pickup */
    public function pickup(CarrierAccount $account, array $pickup, string $key): string
    {
        $this->cannot('pickup');
    }

    private function cannot(string $what): never
    {
        throw new CarrierError(static::LABEL." does not offer this: {$what}.");
    }

    /** @param  callable(PendingRequest): Response  $call */
    protected function call(string $url, callable $call): Response
    {
        try {
            $response = $call($this->http($url)->acceptJson());
        } catch (ConnectionException|RequestException) {
            throw new CarrierError('No connection to the carrier.', true);
        } catch (DomainRuleViolation $e) {
            throw new CarrierError($e->getMessage());
        }

        if (! $response->successful()) {
            $said = $this->said($response);
            $said = $said === null ? '.' : ': '.mb_substr(strip_tags($said), 0, 300);
            throw new CarrierError("The carrier answered with {$response->status()}{$said}", $response->status() === 429 || $response->status() >= 500, $response->status());
        }

        return $response;
    }

    /** Addresses that people enter lead only to the public internet. */
    protected function http(string $url): PendingRequest
    {
        return PublicAddress::http($url, 25);
    }

    /** The words in a refusal. */
    protected function said(Response $response): ?string
    {
        return is_array($response->json()) && is_string($response->json('message')) ? $response->json('message') : null;
    }
}
