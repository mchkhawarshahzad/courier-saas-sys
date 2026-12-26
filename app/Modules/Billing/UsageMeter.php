<?php

namespace App\Modules\Billing;

use App\Modules\Billing\Exceptions\LimitReached;
use App\Modules\Billing\Models\Addon;
use App\Modules\Billing\Models\PlatformInvoice;
use App\Modules\Billing\Models\UsageRecord;
use App\Modules\Carriers\Models\CarrierShipment;
use App\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\DB;

/** Writes down what is billed, or costs us money, by use. Each source is counted once. */
class UsageMeter
{
    /**
     * Use beyond a limit, if the company pays per use. Otherwise it is refused with this message.
     *
     * @param  list<string>  $sources
     */
    public function beyond(Tenant $tenant, string $metric, array $sources, string $month, string $message): void
    {
        $paid = TenantAddons::active($tenant, 'metered')->first(fn (array $a) => $a['addon']->feature_key === $metric && $a['usage_price'] !== null);

        if (! $paid) {
            throw new LimitReached($message);
        }

        if ($this->isBehind($tenant)) {
            throw new LimitReached(__('An invoice for your subscription is overdue, so nothing can be added beyond your plan. Pay it to go on.'));
        }

        $cap = $paid['addon']->monthly_cap;

        if ($cap !== null && (int) UsageRecord::query()->where('tenant_id', $tenant->id)->where('metric', $metric)->where('month', $month)->sum('quantity') + count($sources) > $cap) {
            throw new LimitReached(__('This passes the most you can use beyond your plan in a month (:count).', ['count' => number_format($cap)]));
        }

        $this->write($tenant, $metric, $sources, $paid, $month);
    }

    /** A parcel was booked with a carrier, or that booking was cancelled before it left. */
    public function carrier(CarrierShipment $handover, bool $cancelled = false): void
    {
        $tenant = $handover->tenant;
        $carrier = $handover->account->carrier;

        if ($cancelled) {
            $booked = UsageRecord::query()->where('tenant_id', $tenant->id)->where('metric', 'carrier')->where('source', "handover:{$handover->id}")->first();

            if ($booked && $handover->left_at === null) {
                UsageRecord::query()->insertOrIgnore([...$booked->only(['tenant_id', 'metric', 'addon_id', 'tenant_addon_id', 'unit_price', 'currency']), 'source' => "cancelled:{$handover->id}", 'quantity' => -1, 'month' => now($tenant->timezone)->format('Y-m'), 'occurred_at' => now()]);
            }

            return;
        }

        $held = TenantAddons::active($tenant, 'carrier')->first(fn (array $a) => $a['addon']->carrier === $carrier);

        if ($held) {
            $this->write($tenant, 'carrier', ["handover:{$handover->id}"], $held, now($tenant->timezone)->format('Y-m'));
        }
    }

    /** Pay per use is a kind of loan, so it stops while an invoice is overdue. */
    public function isBehind(Tenant $tenant): bool
    {
        return PlatformInvoice::query()->where('tenant_id', $tenant->id)->where('status', 'open')->where('due_at', '<', now())->exists();
    }

    /**
     * @param  list<string>  $sources
     * @param  array{addon: Addon, quantity: int, usage_price: string|null, currency: string|null, held: Models\TenantAddon|null}  $under
     */
    private function write(Tenant $tenant, string $metric, array $sources, array $under, string $month): void
    {
        $free = $under['held']?->source === 'complimentary' || $under['usage_price'] === null;

        foreach (array_chunk($sources, 500) as $chunk) {
            // A source that is a day, not a thing, is counted up.
            DB::table('usage_records')->upsert(array_map(fn (string $source) => [
                'tenant_id' => $tenant->id, 'metric' => $metric, 'source' => $source, 'addon_id' => $under['addon']->id, 'tenant_addon_id' => $under['held']?->id, 'quantity' => 1,
                'unit_price' => $free ? null : $under['usage_price'], 'currency' => $free ? null : $under['currency'], 'month' => $month, 'occurred_at' => now(),
            ], $chunk), ['tenant_id', 'metric', 'source'], ['quantity' => str_starts_with($chunk[0], 'day:') ? DB::raw('quantity + 1') : DB::raw('quantity')]);
        }
    }
}
