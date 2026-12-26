<?php

namespace App\Modules\Shipments\Http;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Support\Regions;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Address;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Pricing\Quoter;
use App\Modules\Shipments\Booker;
use App\Modules\Shipments\BookingCatalogue;
use App\Modules\Shipments\BookingRules;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\ShipmentBooker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** What the booking form needs, wherever it is shown. */
class BookingForm
{
    public function __construct(private readonly BookingCatalogue $catalogue) {}

    /**
     * For staff: they choose branch, merchant and, when allowed, the price.
     *
     * @param  Collection<int, Branch>  $workplaces
     * @param  array<string, string>  $urls
     * @return array<string, mixed>
     */
    public function staff(Booker $booker, Collection $workplaces, array $urls, bool $counter, ?Shipment $again): array
    {
        $merchants = Merchant::query()->visibleTo($booker->user)->where('status', 'active')->orderBy('business_name')->limit(1000)->get();

        return [
            ...$this->shared($urls, $again), 'mode' => $counter ? 'counter' : 'staff', 'mayPrice' => $booker->maySetPrices(), 'mayCollect' => true,
            'origins' => $workplaces->map(fn (Branch $b) => ['value' => $b->ulid, 'label' => $b->title()])->values(),
            'branches' => $this->catalogue->branches->map(fn (Branch $b) => ['value' => $b->ulid, 'label' => $b->title()])->values(),
            'merchants' => $merchants->map(fn (Merchant $m) => ['value' => $m->ulid, 'label' => $m->business_name.' · '.$m->code, 'account' => $m->billing_type !== 'cash', 'currency' => $m->currency, 'sender' => BookingRules::senderFrom($m)])->values(),
            'payments' => array_map(__(...), Shipment::PAYMENT),
            'initial' => $this->initial($again, $workplaces->first()),
        ];
    }

    /**
     * For merchants, customers and visitors: branch and price follow from the addresses.
     *
     * @param  array<string, string>  $urls
     * @return array<string, mixed>
     */
    public function online(Booker $booker, array $urls, Request $request): array
    {
        $user = $booker->user;
        $again = $user && is_string($request->query('again')) ? Shipment::query()->visibleTo($user)->with(['pieces', 'service', 'parcelCategory'])->where('ulid', $request->query('again'))->first() : null;
        $initial = $this->initial($again, null);
        $places = $user ? Address::query()->ownedBy($user)->places()->get() : collect();

        if (! $again) {
            $place = $places->first();
            $initial['sender'] = [...$initial['sender'], ...array_filter($place?->contact() ?? ($booker->merchant ? BookingRules::senderFrom($booker->merchant) : ($user ? $user->only(['name', 'email', 'phone']) : [])))];
            $initial['address'] = $place?->ulid;
            $initial = $this->fromCalculator($request, $initial);
        }

        $payments = array_diff_key(Shipment::PAYMENT, in_array($booker->merchant?->billing_type, ['account', 'prepaid'], true) ? [] : ['account' => 1]);

        return [
            ...$this->shared($urls, $again), 'mode' => 'online', 'mayPrice' => false, 'mayCollect' => $booker->isMerchant(), 'mayRemember' => $user !== null,
            'origins' => [], 'branches' => [], 'merchants' => [], 'payments' => array_map(__(...), $payments),
            'places' => $places->map(fn (Address $a) => ['value' => $a->ulid, 'label' => $a->title(), 'contact' => $a->contact()])->values(),
            'initial' => [...$initial, 'payment_method' => $again && isset($payments[$again->payment_method]) ? $again->payment_method : array_key_last(array_intersect_key($payments, ['sender_cash' => 1, 'account' => 1]))],
        ];
    }

    /** @return array<string, mixed> */
    public static function onlineRules(): array
    {
        return [...BookingRules::online(), 'operation_id' => ['required', 'uuid'], 'address' => ['nullable', 'string', 'size:26']];
    }

    /**
     * Checks a booking from the website or the portal. A saved address replaces what was typed.
     *
     * @return array<string, mixed>
     */
    public static function validated(Request $request, ?User $user): array
    {
        $input = $request->validate(self::onlineRules(), BookingRules::messages(), BookingRules::names());

        if (! empty($input['address'])) {
            $place = $user ? Address::query()->ownedBy($user)->places()->where('ulid', $input['address'])->first() : null;
            $place ?? throw new DomainRuleViolation(__('This address is no longer in your list. Choose another.'));
            $input = [...$input, 'sender' => $place->contact(), 'address_id' => $place->id];
        }

        return $input;
    }

    /** The price while the form is being filled in. Incomplete input is not an error here. */
    public function quote(Request $request, Booker $booker, BookingCatalogue $catalogue): JsonResponse
    {
        $rules = collect(BookingRules::rules())->only(['service', 'merchant', 'origin_branch', 'destination_branch', 'currency', 'promo_code', 'cod_amount', 'declared_value', 'discount', 'freight', 'insured', 'pieces', 'pieces.*.weight', 'pieces.*.length', 'pieces.*.width', 'pieces.*.height', 'sender.country', 'receiver.country'])->all();
        $rules['merchant'] = $rules['origin_branch'] = $rules['destination_branch'];
        $loose = ['city' => ['nullable', 'string', 'max:120'], 'postal_code' => ['nullable', 'string', 'max:20']];
        $input = $request->validate([...$rules, ...Arr::prependKeysWith($loose, 'sender.'), ...Arr::prependKeysWith($loose, 'receiver.')], BookingRules::messages(), BookingRules::names());
        $quote = app(ShipmentBooker::class)->quote($input, $booker, $catalogue);

        return response()->json([
            'actual' => $quote->actualWeight, 'volumetric' => $quote->volumetricWeight, 'chargeable' => $quote->chargeableWeight,
            'charges' => array_map(fn ($c) => ['description' => Quoter::describe($c['description']), 'amount' => $c['amount']->format()], $quote->charges),
            'total' => $quote->total->format(),
            'branch' => $booker->isStaff() ? $catalogue->branchFor($input['receiver']['country'], (string) ($input['receiver']['city'] ?? ''), $input['receiver']['postal_code'] ?? null)?->ulid : null,
        ]);
    }

    public static function serviceLabel(ServiceType $service): string
    {
        return __($service->name).' · '.self::duration($service);
    }

    public static function duration(ServiceType $service): string
    {
        $hours = $service->transit_hours;

        return $hours % 24 === 0 ? trans_choice('{1} 1 day|[2,*] :count days', intdiv($hours, 24)) : __(':count hours', ['count' => $hours]);
    }

    /**
     * @param  array<string, string>  $urls
     * @return array<string, mixed>
     */
    private function shared(array $urls, ?Shipment $again): array
    {
        $tenant = $this->catalogue->tenant;

        return [
            'operationId' => (string) Str::uuid(), 'urls' => $urls, 'currency' => $tenant->currency, 'currencies' => $this->catalogue->prices->currencies(),
            'countries' => array_map(fn ($code, $name) => ['value' => $code, 'label' => $name], array_keys(Regions::countries()), Regions::countries()),
            'services' => $this->catalogue->services->map(fn (ServiceType $s) => ['value' => $s->ulid, 'label' => self::serviceLabel($s), 'scope' => $s->scope])->values(),
            'categories' => $this->catalogue->categories->map(fn ($c) => ['value' => $c->ulid, 'label' => __($c->name)])->values(),
            'windows' => Shipment::PICKUP_WINDOWS, 'today' => now($tenant->timezone)->toDateString(),
        ];
    }

    /** @return array<string, mixed> an empty form, or a copy of an earlier shipment */
    private function initial(?Shipment $from, ?Branch $origin): array
    {
        $country = $this->catalogue->tenant->country;
        $party = fn (string $p) => collect(array_keys(BookingRules::contact()))->mapWithKeys(fn ($k) => [$k => $from ? $from->getAttribute("{$p}_{$k}") : ($k === 'country' ? $country : null)])->all();

        return [
            'sender' => $party('sender'), 'receiver' => $party('receiver'),
            'merchant' => $from?->merchant?->ulid, 'service' => $from?->service->ulid, 'category' => $from?->parcelCategory?->ulid,
            'origin_branch' => $from ? $from->origin->ulid : $origin?->ulid, 'destination_branch' => $from?->destination?->ulid,
            'payment_method' => $from->payment_method ?? 'sender_cash',
            'pieces' => $from ? $from->pieces->map->only(['weight', 'length', 'width', 'height', 'contents'])->all() : [['weight' => null, 'length' => null, 'width' => null, 'height' => null, 'contents' => null]],
        ];
    }

    /**
     * Carries over what was typed into the rate calculator.
     *
     * @param  array<string, mixed>  $initial
     * @return array<string, mixed>
     */
    private function fromCalculator(Request $request, array $initial): array
    {
        $given = array_map(fn ($v) => mb_substr($v, 0, 120), array_filter($request->only(['from_country', 'from_city', 'to_country', 'to_city', 'weight', 'length', 'width', 'height', 'service']), fn ($v) => is_string($v) && $v !== ''));

        foreach (['from' => 'sender', 'to' => 'receiver'] as $key => $party) {
            foreach (['country', 'city'] as $field) {
                if (isset($given["{$key}_{$field}"]) && ($field === 'city' || isset(Regions::countries()[$given["{$key}_{$field}"]]))) {
                    $initial[$party][$field] = $given["{$key}_{$field}"];
                }
            }
        }

        $initial['pieces'][0] = [...$initial['pieces'][0], ...array_intersect_key($given, ['weight' => 1, 'length' => 1, 'width' => 1, 'height' => 1])];
        $initial['service'] = $given['service'] ?? $initial['service'];

        return $initial;
    }
}
