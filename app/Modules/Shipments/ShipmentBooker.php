<?php

namespace App\Modules\Shipments;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Billing\Entitlements;
use App\Modules\Branches\Models\Branch;
use App\Modules\Customs\Customs;
use App\Modules\Finance\ShipmentMoney;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Enums\MerchantStatus;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Messaging\Happenings;
use App\Modules\Pricing\Distance;
use App\Modules\Pricing\Models\Promotion;
use App\Modules\Pricing\NoRate;
use App\Modules\Pricing\Quote;
use App\Modules\Pricing\Quoter;
use App\Modules\Pricing\Route;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentStatus;
use App\Modules\Sla\Slas;
use App\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The only way a shipment comes into being. prepare() turns checked input into
 * rows; persist() writes any number of them in one transaction. One booking and
 * fifty thousand imported ones take the same path.
 */
class ShipmentBooker
{
    public function __construct(
        private readonly Quoter $quoter,
        private readonly TrackingNumbers $numbers,
        private readonly Entitlements $entitlements,
        private readonly TenantContext $context,
        private readonly Custody $custody,
        private readonly ShipmentMoney $money,
        private readonly Happenings $happenings,
        private readonly Customs $customs,
        private readonly Slas $slas,
    ) {}

    /** @param  array<string, mixed>  $input  validated by BookingRules */
    public function book(array $input, User|Booker $actor, string $source, string $operationId, ?BookingCatalogue $catalogue = null): Shipment
    {
        $catalogue ??= app(BookingCatalogue::class);

        return $this->persist([$operationId => $this->prepare($input, $actor, $catalogue)], $actor, $source, $catalogue)[$operationId];
    }

    /** @param  array<string, mixed>  $input */
    public function quote(array $input, User|Booker $actor, BookingCatalogue $catalogue): Quote
    {
        $service = $catalogue->services->firstWhere('ulid', $input['service']) ?? throw new DomainRuleViolation(__('Choose a service that is in use.'));
        $actor = Booker::of($actor);
        $place = fn (string $party) => array_intersect_key($input[$party], ['country' => 1, 'city' => 1, 'postal_code' => 1]);
        $branch = fn (?string $ulid) => $ulid ? $catalogue->branches->firstWhere('ulid', $ulid) : null;
        [$from, $to] = [$place('sender'), $place('receiver')];
        $start = ($actor->isStaff() ? $branch($input['origin_branch'] ?? null) : null) ?? $catalogue->collectorFor($from['country'], (string) ($from['city'] ?? ''), $from['postal_code'] ?? null);
        $end = ($actor->isStaff() ? $branch($input['destination_branch'] ?? null) : null) ?? $catalogue->branchFor($to['country'], (string) ($to['city'] ?? ''), $to['postal_code'] ?? null);
        $route = new Route($from, $to, Distance::between($start, $end));
        $scope = $route->scope();
        $merchant = $actor->isMerchant() ? $actor->merchant : ($actor->isStaff() && ($input['merchant'] ?? null) ? $catalogue->merchant($input['merchant']) : null);
        $currency = $this->currency($input, $merchant, $catalogue);

        if (! $service->serves($scope)) {
            throw new DomainRuleViolation(__(':service is not available for :scope shipments.', ['service' => __($service->name), 'scope' => __($scope)]));
        }

        if ($scope === 'international') {
            $this->customs->assertAllowed();
        }

        // A typed freight of zero is a price too; a discount of zero is not a discount.
        $priced = filled($input['freight'] ?? null) || trim((string) ($input['discount'] ?? ''), '0.') !== '';

        if ($priced && ! $actor->maySetPrices()) {
            throw new DomainRuleViolation(__('You need the permission "Set prices" to give a discount or type a freight price.'));
        }

        try {
            return $this->quoter->quote($catalogue->prices, $service, $route, $input['pieces'], $input, $currency, $merchant?->id);
        } catch (NoRate $e) {
            throw $actor->isStaff() ? $e : new DomainRuleViolation(__('We have no online price for this parcel. Please contact us.'));
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{shipment: array<string, mixed>, origin: Branch, pieces: list<array<string, mixed>>, quote: Quote, customs: array<string, mixed>|null}
     */
    public function prepare(array $input, User|Booker $actor, BookingCatalogue $catalogue): array
    {
        $actor = Booker::of($actor);
        $quote = $this->quote($input, $actor, $catalogue);
        /** @var Branch $origin */
        $origin = $actor->isStaff() ? $this->branch($catalogue, $input['origin_branch']) : $this->originFor($catalogue, $actor, $input['sender']);

        if (! $actor->sees($origin->id)) {
            throw new DomainRuleViolation(__('You can only book from a branch you work with.'));
        }

        $receiver = $input['receiver'];
        $destination = $actor->isStaff() && ($input['destination_branch'] ?? null)
            ? $this->branch($catalogue, $input['destination_branch'])
            : $catalogue->branchFor($receiver['country'], $receiver['city'], $receiver['postal_code'] ?? null);
        $category = ($input['category'] ?? null)
            ? ($catalogue->categories->firstWhere('ulid', $input['category']) ?? throw new DomainRuleViolation(__('Choose a parcel category that is in use.')))
            : null;
        $merchant = match (true) {
            $actor->isMerchant() => $this->active($actor->merchant ?? throw new DomainRuleViolation(__('Choose a merchant from the list.'))),
            $actor->isStaff() && ($input['merchant'] ?? null) => $this->merchant($catalogue, $actor, $input['merchant']),
            default => null,
        };

        if ($input['payment_method'] === 'account' && ! in_array($merchant?->billing_type, ['account', 'prepaid'], true)) {
            throw new DomainRuleViolation(__('This merchant pays per shipment and has no account to charge.'));
        }

        $abroad = $input['sender']['country'] !== $receiver['country'];

        if ($abroad) {
            $this->customs->check($receiver['country'], [...array_map(fn ($p) => [(string) ($p['contents'] ?? ''), null], $input['pieces']), [$category->name ?? '', null], ...array_map(fn ($i) => [$i['description'], $i['hs_code']], $input['customs']['items'] ?? [])]);
        } elseif ($input['customs'] ?? null) {
            throw new DomainRuleViolation(__('This shipment stays in its country and needs no customs declaration.'));
        }

        $zone = $catalogue->tenant->timezone;
        $service = $catalogue->services->firstWhere('ulid', $input['service']);
        $starts = now();

        if ($input['pickup_date'] ?? null) {
            $day = Carbon::createFromFormat('Y-m-d H:i', $input['pickup_date'].' '.substr($input['pickup_window'] ?? '09:00', 0, 5), $zone);

            if ($day->copy()->endOfDay()->isPast()) {
                throw new DomainRuleViolation(__('The pickup date is in the past.'));
            }

            $starts = $day->isFuture() ? $day->utc() : $starts;
        }

        $row = [
            'merchant_id' => $merchant?->id, 'customer_id' => $actor->customerId(), 'address_id' => $input['address_id'] ?? null, 'order_ref' => $input['order_ref'] ?? null,
            'parent_id' => $input['parent_id'] ?? null, 'relation' => $input['relation'] ?? null,
            'service_type_id' => $service->id, 'is_priority' => $service->is_priority, 'parcel_category_id' => $category?->id,
            'origin_branch_id' => $origin->id, 'destination_branch_id' => $destination?->id,
            'piece_count' => count($input['pieces']),
            'actual_weight' => $quote->actualWeight, 'volumetric_weight' => $quote->volumetricWeight, 'chargeable_weight' => $quote->chargeableWeight,
            'declared_value' => ($input['declared_value'] ?? null) ?: '0', 'is_insured' => (bool) ($input['insured'] ?? false), 'cod_amount' => ($input['cod_amount'] ?? null) ?: '0',
            'payment_method' => $input['payment_method'], 'total_amount' => $quote->total->amount(), 'currency' => $quote->total->currency,
            'rate_card_version_id' => $quote->versionId, 'promotion_id' => $quote->promotionId, 'exchange_rate' => $quote->exchangeRate,
            'instructions' => $input['instructions'] ?? null, 'pickup_date' => $input['pickup_date'] ?? null, 'pickup_window' => $input['pickup_window'] ?? null,
            'expected_delivery_at' => $starts->copy()->addHours($service->transit_hours),
            'delivery_window' => $input['delivery_window'] ?? null,
        ];

        foreach (['sender', 'receiver'] as $party) {
            foreach (['name', 'company', 'phone', 'email', 'line1', 'line2', 'city', 'state', 'postal_code', 'country'] as $key) {
                $row["{$party}_{$key}"] = $input[$party][$key] ?? null;
            }
        }

        return ['shipment' => $row, 'origin' => $origin, 'pieces' => array_values($input['pieces']), 'quote' => $quote, 'customs' => $abroad ? ($input['customs'] ?? null) : null];
    }

    /**
     * Writes prepared bookings together. A key that was booked before returns the
     * shipment from that time, so sending the same request twice is harmless.
     *
     * @param  array<string, array{shipment: array<string, mixed>, origin: Branch, pieces: list<array<string, mixed>>, quote: Quote, customs: array<string, mixed>|null}>  $prepared  operation id => booking
     * @return array<string, Shipment>
     */
    public function persist(array $prepared, User|Booker $actor, string $source, BookingCatalogue $catalogue): array
    {
        for ($try = 1; ; $try++) {
            $booked = $this->alreadyBooked(array_keys($prepared));
            $open = array_diff_key($prepared, $booked);

            if ($open === []) {
                return $booked;
            }

            try {
                return $booked + DB::transaction(fn () => $this->write($open, $actor, $source, $catalogue), attempts: 3);
            } catch (UniqueConstraintViolationException $e) {
                // Either the same request arrived twice, or a changed number pattern met an old number. Both resolve on a new round.
                if ($try === 5) {
                    throw $e;
                }
            }
        }
    }

    /**
     * @param  array<string, array{shipment: array<string, mixed>, origin: Branch, pieces: list<array<string, mixed>>, quote: Quote, customs: array<string, mixed>|null}>  $prepared
     * @return array<string, Shipment>
     */
    private function write(array $prepared, User|Booker $actor, string $source, BookingCatalogue $catalogue): array
    {
        $actor = Booker::of($actor);
        $tenant = $catalogue->tenant;
        $count = count($prepared);
        $now = now();
        $local = $now->copy()->setTimezone($tenant->timezone);
        $this->holdMerchants($prepared);
        $this->usePromotions($prepared);
        $status = ShipmentStatus::query()->where('category', StatusCategory::Booked)->where('is_system', true)->firstOrFail();
        $tracking = $this->numbers->reserve('tracking', $count);
        $awb = $this->numbers->reserve('awb', $count);
        $shipments = $ulids = [];
        $i = 0;

        foreach ($prepared as $operation => $booking) {
            $ulids[$operation] = (string) Str::ulid();
            $shipments[$operation] = [
                ...$booking['shipment'],
                'ulid' => $ulids[$operation], 'tenant_id' => $tenant->id, 'source' => $source,
                'tracking_no' => TrackingNumbers::format($catalogue->settings->tracking_pattern, $tracking + $i, $booking['origin']->code, $local),
                'awb_no' => TrackingNumbers::format($catalogue->settings->awb_pattern, $awb + $i, $booking['origin']->code, $local),
                'status' => $status->code, 'category' => $status->category->value, 'status_changed_at' => $now,
                'booked_by' => $actor->user?->id, 'created_at' => $now, 'updated_at' => $now,
            ];
            $i++;
        }

        foreach (array_chunk(array_values($shipments), 200) as $chunk) {
            DB::table('shipments')->insert($chunk);
        }

        $models = Shipment::query()->whereIn('ulid', array_values($ulids))->get()->keyBy('ulid');
        $pieces = $charges = $events = $result = [];

        foreach ($prepared as $operation => $booking) {
            /** @var Shipment $shipment */
            $shipment = $result[$operation] = $models[$ulids[$operation]];
            $many = count($booking['pieces']) > 1;
            $keys = ['tenant_id' => $tenant->id, 'shipment_id' => $shipment->id];

            foreach ($booking['pieces'] as $n => $piece) {
                $pieces[] = [
                    ...$keys, 'piece_no' => $n + 1, 'barcode' => $shipment->tracking_no.($many ? sprintf('-%02d', $n + 1) : ''),
                    'weight' => $piece['weight'], 'length' => $piece['length'] ?? null, 'width' => $piece['width'] ?? null,
                    'height' => $piece['height'] ?? null, 'contents' => $piece['contents'] ?? null,
                ];
            }

            foreach ($booking['quote']->charges as $n => $charge) {
                $charges[] = [...$keys, 'position' => $n + 1, 'kind' => $charge['kind'], 'description' => $charge['description'], 'amount' => $charge['amount']->amount(), 'currency' => $charge['amount']->currency];
            }

            $events[] = [
                ...$keys, 'to_status' => $status->code, 'category' => $status->category->value, 'branch_id' => $booking['origin']->id, 'user_id' => $actor->user?->id,
                'actor_name' => $actor->name, 'is_public' => $status->is_public, 'operation_id' => $operation, 'occurred_at' => $now, 'created_at' => $now,
            ];
        }

        foreach (['shipment_pieces' => $pieces, 'shipment_charges' => $charges, 'shipment_events' => $events] as $table => $rows) {
            foreach (array_chunk($rows, 1000) as $chunk) {
                DB::table($table)->insert($chunk);
            }
        }

        foreach ($prepared as $operation => $booking) {
            if ($booking['customs'] ?? null) {
                $this->customs->declare($result[$operation], $actor->user, $booking['customs']);
            }
        }

        $this->custody->start($models->pluck('id')->all(), $actor->user?->id, $actor->name);
        $this->entitlements->useShipments($tenant, array_values(array_map(fn (Shipment $s) => $s->id, $result)));
        $this->money->booked($result, $source === 'return');
        $this->slas->booked($result);
        $this->happenings->addMany('shipment.booked', array_values(array_map(fn (Shipment $s) => [$s->merchant_id, $s->id, ['status' => $s->status, 'group' => $status->category->value, 'at' => $now->timestamp, 'many' => $source === 'return' ? 2 : $count]], $result)));

        return $result;
    }

    /**
     * @param  list<string>  $operations
     * @return array<string, Shipment>
     */
    private function alreadyBooked(array $operations): array
    {
        $done = DB::table('shipment_events')->where('tenant_id', $this->context->idOrFail())
            ->whereIn('operation_id', $operations)->pluck('shipment_id', 'operation_id');
        $shipments = $done->isEmpty() ? collect() : Shipment::query()->findMany($done->values())->keyBy('id');

        return $done->map(fn ($id) => $shipments[$id])->all();
    }

    /**
     * Where a parcel from this sender enters the network, when staff do not choose.
     *
     * @param  array<string, mixed>  $sender
     */
    public function originFor(BookingCatalogue $catalogue, Booker $actor, array $sender): Branch
    {
        if (! $catalogue->acceptsOnline()) {
            throw new DomainRuleViolation(__('Online booking is closed at the moment. Please contact us.'));
        }

        $home = $actor->merchant ? $catalogue->branches->firstWhere('id', $actor->merchant->branch_id) : null;

        return $home
            ?? $catalogue->collectorFor($sender['country'], $sender['city'], $sender['postal_code'] ?? null)
            ?? $catalogue->branches->firstWhere('id', $catalogue->settings->online_branch_id)
            ?? throw new DomainRuleViolation(__('We do not collect in :city yet. Please contact us.', ['city' => $sender['city']]));
    }

    /**
     * One currency per shipment, for charges, declared value and cash on delivery.
     *
     * @param  array<string, mixed>  $input
     */
    private function currency(array $input, ?Merchant $merchant, BookingCatalogue $catalogue): string
    {
        $currency = ($input['currency'] ?? null) ?: ($merchant->currency ?? $catalogue->tenant->currency);

        return in_array($currency, $catalogue->prices->currencies(), true) ? $currency
            : throw new DomainRuleViolation(__('There is no exchange rate for :currency. Add one under Prices, Currencies.', ['currency' => $currency]));
    }

    /**
     * Before anything is read, so bookings of one merchant see each other when the credit is checked.
     *
     * @param  array<string, array{shipment: array<string, mixed>, origin: Branch, pieces: list<array<string, mixed>>, quote: Quote, customs: array<string, mixed>|null}>  $prepared
     */
    private function holdMerchants(array $prepared): void
    {
        $ids = array_filter(array_map(fn (array $b) => $b['shipment']['payment_method'] === 'account' ? $b['shipment']['merchant_id'] : null, $prepared));

        if ($ids !== []) {
            Merchant::query()->whereIn('id', array_unique($ids))->orderBy('id')->lockForUpdate()->get();
        }
    }

    /**
     * Counts each use. The condition in the statement holds the limit when many book at once.
     *
     * @param  array<string, array{shipment: array<string, mixed>, origin: Branch, pieces: list<array<string, mixed>>, quote: Quote, customs: array<string, mixed>|null}>  $prepared
     */
    private function usePromotions(array $prepared): void
    {
        $uses = array_count_values(array_filter(array_map(fn (array $b) => $b['quote']->promotionId, $prepared)));
        ksort($uses);

        foreach ($uses as $id => $count) {
            if (Promotion::query()->whereKey($id)->where(fn ($q) => $q->whereNull('usage_limit')->orWhereRaw('used + ? <= usage_limit', [$count]))->increment('used', $count) === 0) {
                throw new DomainRuleViolation(__('A promotion in this booking has just been used up. Check the price and book again.'));
            }
        }
    }

    private function branch(BookingCatalogue $catalogue, string $ulid): Branch
    {
        return $catalogue->branches->firstWhere('ulid', $ulid) ?? throw new DomainRuleViolation(__('Choose a branch that is open.'));
    }

    private function merchant(BookingCatalogue $catalogue, Booker $actor, string $ulid): Merchant
    {
        $merchant = $catalogue->merchant($ulid);

        if (! $merchant || ($merchant->branch_id !== null && ! $actor->sees($merchant->branch_id))) {
            throw new DomainRuleViolation(__('Choose a merchant from the list.'));
        }

        return $this->active($merchant);
    }

    private function active(Merchant $merchant): Merchant
    {
        return $merchant->status === MerchantStatus::Active ? $merchant
            : throw new DomainRuleViolation(__(':name cannot book: the account is :status.', ['name' => $merchant->business_name, 'status' => mb_strtolower(__($merchant->status->label()))]));
    }
}
