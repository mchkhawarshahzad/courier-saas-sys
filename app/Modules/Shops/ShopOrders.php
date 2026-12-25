<?php

namespace App\Modules\Shops;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Api\Http\BookingInput;
use App\Modules\Merchants\MerchantRequests;
use App\Modules\Messaging\Models\Happening;
use App\Modules\Shipments\BookingCatalogue;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\ShipmentBooker;
use App\Modules\Shops\Models\Integration;
use App\Modules\Shops\Models\IntegrationOrder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

/** From an order in a shop to a shipment. However often and by whichever way an order arrives, it is one row and one shipment. */
class ShopOrders
{
    public function __construct(private readonly BookingInput $input, private readonly ShipmentBooker $booker, private readonly MerchantRequests $requests) {}

    /** @param  array<string, mixed>  $o  see ShopAdapter::orders() */
    public static function isCashOnDelivery(Integration $shop, array $o): bool
    {
        return strcasecmp((string) ($o['method'] ?? ''), $shop->setting('cod') ?: 'cod') === 0;
    }

    /**
     * What the shop says about an order now.
     *
     * @param  array<string, mixed>  $o
     * @return IntegrationOrder|null null when it is none of our business (yet)
     */
    public function take(Integration $shop, array $o): ?IntegrationOrder
    {
        $wanted = $this->wants($shop, $o);
        $where = ['integration_id' => $shop->id, 'external_id' => $o['external_id']];

        if (! $wanted && ! IntegrationOrder::query()->where($where)->exists()) {
            return null;
        }

        return DB::transaction(function () use ($shop, $o, $wanted, $where) {
            IntegrationOrder::query()->createOrFirst($where, ['number' => mb_substr((string) $o['number'], 0, 80), 'data' => $o, 'ordered_at' => isset($o['ordered_at']) ? Carbon::parse($o['ordered_at'], 'UTC') : now()]);
            $order = IntegrationOrder::query()->where($where)->lockForUpdate()->firstOrFail();

            if ($order->shipment_id !== null) {
                $o['cancelled'] && $this->cancel($shop, $order);

                return $order;
            }

            // Corrected here: the shop does not know better. Left out here: it stays out.
            $new = $order->is_edited ? ($order->data ?? $o) : $o;
            $state = match (true) {
                $order->state === 'ignored' => 'ignored',
                ! $wanted => 'gone',
                $order->state === 'problem' && $new == $order->data => 'problem',
                default => 'waiting',
            };
            $order->update(['data' => $new, 'number' => mb_substr((string) $o['number'], 0, 80), 'state' => $state, 'reason' => $state === 'problem' ? $order->reason : null]);

            if ($state === 'waiting' && $shop->setting('book') === 'auto') {
                BookOrder::dispatch($order->id)->afterCommit();
            }

            return $order;
        }, attempts: 3);
    }

    /** @param  array<string, mixed>  $o */
    private function wants(Integration $shop, array $o): bool
    {
        $open = array_filter(array_map(fn ($s) => mb_strtolower(trim($s)), explode(',', $shop->setting('statuses'))));

        return ! $o['cancelled'] && ($open === [] || in_array(mb_strtolower((string) $o['status']), $open, true)) && ($o['paid'] || self::isCashOnDelivery($shop, $o));
    }

    /** Books it, or writes down why it cannot be booked. */
    public function book(IntegrationOrder $order): IntegrationOrder
    {
        try {
            return DB::transaction(function () use ($order) {
                $row = IntegrationOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

                if ($row->shipment_id !== null || ! in_array($row->state, ['waiting', 'problem'], true)) {
                    return $row;
                }

                $shop = $row->integration()->with('user.merchant', 'merchant')->firstOrFail();
                $catalogue = app(BookingCatalogue::class);
                $shipment = $this->booker->book($this->input->read($this->booking($shop, $row, $catalogue), $shop->user, $catalogue), $shop->user, 'shop', Uuid::uuid5(Uuid::NAMESPACE_URL, "shop:{$row->ulid}")->toString(), $catalogue);
                $row->update(['state' => 'booked', 'reason' => null, 'shipment_id' => $shipment->id]);

                if ($shop->adapter()::POLLS) {
                    $this->tell($row);
                }

                return $row;
            }, attempts: 3);
        } catch (ValidationException $e) {
            $why = implode(' ', array_unique(array_merge(...array_values($e->errors()))));
        } catch (DomainRuleViolation $e) {
            $why = $e->getMessage();
        }

        IntegrationOrder::query()->whereKey($order->id)->whereNull('shipment_id')->whereIn('state', ['waiting', 'problem'])->update(['state' => 'problem', 'reason' => mb_substr($why, 0, 500)]);

        return $order->refresh();
    }

    /** @return array<string, mixed> as the API takes it */
    private function booking(Integration $shop, IntegrationOrder $order, BookingCatalogue $catalogue): array
    {
        $o = $order->data ?? throw new DomainRuleViolation(__('The content of this order was deleted because it is old.'));
        $cod = self::isCashOnDelivery($shop, $o) ? (string) $o['due'] : '0';
        $currency = $shop->merchant->currency ?? $catalogue->tenant->currency;

        if ((float) $cod > 0 && $o['currency'] !== $currency) {
            throw new DomainRuleViolation(__('The shop sells in :a, but we collect cash in :b.', ['a' => $o['currency'], 'b' => $currency]));
        }

        $items = implode(', ', array_map(fn ($i) => ($i['quantity'] > 1 ? "{$i['quantity']} × " : '').$i['name'], $o['items'] ?? []));

        return [
            'order_ref' => $order->number, 'service' => ($o['service'] ?? null) ?: $shop->setting('service'), 'receiver' => array_filter($o['receiver'], filled(...)), 'cod_amount' => $cod, 'instructions' => mb_substr((string) ($o['note'] ?? ''), 0, 500),
            'pieces' => [['weight' => ($o['weight'] ?? null) ?: ($shop->setting('weight') ?: '1'), 'contents' => mb_substr($items, 0, 191)]],
            ...array_filter(['address' => $shop->setting('address')]),
        ];
    }

    /**
     * Corrected by the merchant.
     *
     * @param  array<string, mixed>  $changes
     */
    public function correct(IntegrationOrder $order, array $changes): void
    {
        DB::transaction(function () use ($order, $changes) {
            $row = IntegrationOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($row->shipment_id !== null || $row->data === null) {
                throw new DomainRuleViolation(__('This order can no longer be changed here.'));
            }

            $row->update(['data' => [...$row->data, ...$changes], 'is_edited' => true, 'state' => 'waiting', 'reason' => null]);
        });
    }

    public function ignore(IntegrationOrder $order, bool $out): void
    {
        IntegrationOrder::query()->whereKey($order->id)->whereNull('shipment_id')->whereIn('state', $out ? ['waiting', 'problem'] : ['ignored'])->update(['state' => $out ? 'ignored' : 'waiting', 'reason' => null]);
    }

    /** Cancelled in the shop after the booking: asked for as the merchant would, once. */
    private function cancel(Integration $shop, IntegrationOrder $order): void
    {
        if ($order->reason !== null) {
            return;
        }

        $shipment = $order->shipment()->firstOrFail();

        if (! $shipment->category->isClosed()) {
            try {
                $this->requests->ask($shop->user, 'cancellation', [$shipment->ulid], ['reason' => __('The order was cancelled in the shop.')]);
                $order->update(['reason' => __('Cancelled in the shop. We asked for the cancellation of the shipment.')]);
            } catch (DomainRuleViolation $e) {
                $order->update(['reason' => __('Cancelled in the shop, but the shipment can no longer be cancelled.')]);
            }
        }
    }

    /**
     * Shipments moved: their shops hear of what matters to them.
     *
     * @param  Collection<int, Happening>  $happenings
     */
    public function write(Collection $happenings): void
    {
        $ids = $happenings->where('kind', 'shipment.status_changed')->filter(fn ($h) => in_array($h->data['group'], ['delivered', 'returned'], true))->pluck('subject_id')->unique();

        if ($ids->isNotEmpty()) {
            IntegrationOrder::query()->whereIn('shipment_id', $ids)->whereHas('integration', fn ($q) => $q->whereNull('removed_at')->where('provider', '!=', 'custom'))->get()->each($this->tell(...));
        }
    }

    /** What exactly is decided when the shop is called, from where the parcel is then. */
    public function tell(IntegrationOrder $order): void
    {
        $order->update(['tell_state' => 'waiting', 'tell_attempts' => 0, 'tell_next_at' => now()->addMinutes(10), 'tell_error' => null]);
        TellShop::dispatch($order->id, 0)->afterCommit();
    }

    /** What the shop should know of the end of the journey. */
    public static function result(Shipment $s): ?string
    {
        return in_array($s->category->value, ['delivered', 'returned'], true) ? $s->category->value : null;
    }
}
