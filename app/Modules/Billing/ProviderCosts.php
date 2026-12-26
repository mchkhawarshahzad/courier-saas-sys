<?php

namespace App\Modules\Billing;

use App\Modules\Billing\Models\Addon;
use App\Modules\Billing\Models\AddonCost;
use App\Modules\Billing\Models\PlatformCost;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Works out what providers ask for add-ons in one month. Doing it again replaces the numbers of that month. */
class ProviderCosts
{
    public function month(CarbonInterface $month): void
    {
        $from = $month->copy()->startOfMonth();
        $until = $from->copy()->addMonth();
        $rows = [];

        foreach (Addon::query()->with('costs')->whereHas('costs')->get() as $addon) {
            foreach ($addon->costs->groupBy(fn (AddonCost $c) => "{$c->provider}|{$c->basis}") as $costs) {
                $basis = $costs->first()->basis;

                foreach (match ($basis) {
                    'use' => $this->uses($addon, $from, $until),
                    'sale' => $this->sales($addon, $from, $until),
                    default => $this->months($addon, $from, $until),
                } as [$tenantId, $day, $quantity]) {
                    // The price of that day. Before the first price there is no cost.
                    $cost = $costs->sortByDesc('effective_from')->first(fn (AddonCost $c) => $c->effective_from->toDateString() <= $day);

                    if ($cost && $quantity !== 0) {
                        $key = implode(':', [$from->format('Y-m'), $addon->id, $basis, substr(md5($cost->provider), 0, 8), $cost->currency, $tenantId]);
                        $rows[$key] ??= ['quantity' => 0, 'amount' => '0', 'provider' => $cost->provider, 'currency' => $cost->currency, 'tenant_id' => $tenantId, 'addon_id' => $addon->id, 'description' => "{$addon->name}, ".strtolower(AddonCost::BASES[$basis])];
                        $rows[$key]['quantity'] += $quantity;
                        $rows[$key]['amount'] = bcadd($rows[$key]['amount'], bcmul($cost->amount, (string) $quantity, 4), 4);
                    }
                }
            }
        }

        DB::transaction(function () use ($rows, $from) {
            foreach ($rows as $key => $row) {
                PlatformCost::query()->updateOrCreate(['source_key' => $key], [...$row, 'kind' => 'provider', 'category' => 'providers', 'incurred_on' => $from->toDateString(), 'recorded_by' => 'System']);
            }

            // Use that was cancelled since leaves nothing behind.
            PlatformCost::query()->where('kind', 'provider')->where('source_key', 'like', $from->format('Y-m').':%')->whereNotIn('source_key', array_keys($rows))->update(['quantity' => 0, 'amount' => 0]);
        });
    }

    /** @return Collection<int, array{0: int, 1: string, 2: int}> company, day, quantity */
    private function uses(Addon $addon, CarbonInterface $from, CarbonInterface $until): Collection
    {
        return DB::table('usage_records')->where('addon_id', $addon->id)->where('occurred_at', '>=', $from)->where('occurred_at', '<', $until)
            ->groupByRaw('tenant_id, DATE(occurred_at)')->selectRaw('tenant_id, DATE(occurred_at) as day, SUM(quantity) as n')->get()->map(fn ($r) => [(int) $r->tenant_id, (string) $r->day, (int) $r->n]);
    }

    /** @return Collection<int, array{0: int, 1: string, 2: int}> */
    private function sales(Addon $addon, CarbonInterface $from, CarbonInterface $until): Collection
    {
        return DB::table('tenant_addons')->where('addon_id', $addon->id)->where('starts_at', '>=', $from)->where('starts_at', '<', $until)->get(['tenant_id', 'starts_at', 'quantity'])
            ->map(fn ($r) => [(int) $r->tenant_id, substr((string) $r->starts_at, 0, 10), (int) $r->quantity]);
    }

    /** @return Collection<int, array{0: int, 1: string, 2: int}> each company that had it for any part of the month */
    private function months(Addon $addon, CarbonInterface $from, CarbonInterface $until): Collection
    {
        $held = DB::table('tenant_addons')->where('addon_id', $addon->id)->where('starts_at', '<', min($until, now()))->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $from))->distinct()->pluck('tenant_id');
        // A plan's own add-ons are not logged per month, so only the running month can be told from the plans.
        $bundled = ! now()->between($from, $until) ? collect() : DB::table('subscriptions')->join('plan_addons', 'plan_addons.plan_id', '=', 'subscriptions.plan_id')->where('plan_addons.addon_id', $addon->id)
            ->whereIn('subscriptions.status', ['trialing', 'active', 'grace'])->pluck('subscriptions.tenant_id');
        $known = now()->between($from, $until) ? collect() : DB::table('platform_costs')->where('addon_id', $addon->id)->where('source_key', 'like', $from->format('Y-m').":{$addon->id}:month:%")->where('quantity', '>', 0)->pluck('tenant_id');

        return $held->concat($bundled)->concat($known)->unique()->values()->map(fn ($id) => [(int) $id, min($until->copy()->subDay(), now())->toDateString(), 1]);
    }
}
