<?php

namespace App\Modules\Billing;

use App\Core\Money\Money;
use App\Modules\Billing\Enums\SubscriptionStatus;
use App\Modules\Billing\Models\Subscription;
use App\Tenancy\Enums\TenantStatus;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Contracted recurring revenue from paying subscriptions of active companies.
 * Trials do not count. Currencies are never added together.
 */
class RecurringRevenue
{
    /** @return array<string, array{mrr: Money, arr: Money, subscriptions: int}> keyed by currency */
    public function byCurrency(): array
    {
        $result = [];
        $addons = $this->addons();

        foreach ($this->yearly('subscriptions.currency') as $row) {
            // Add-ons are billed in the currency of the subscription.
            $arr = Money::of($row->yearly, $row->currency)->plus(Money::of($addons[$row->currency] ?? '0', $row->currency));
            $result[$row->currency] = [
                'arr' => $arr,
                'mrr' => $arr->dividedBy(12),
                'subscriptions' => (int) $row->subscriptions,
            ];
        }

        return $result;
    }

    /** @return list<array{plan: string, mrr: Money, subscriptions: int}> largest first, for one currency */
    public function byPlan(string $currency): array
    {
        $addons = $this->addons()[$currency] ?? null;

        return $this->yearly('subscriptions.currency', 'plans.name')
            ->where('currency', $currency)
            ->sortByDesc(fn ($row) => (float) $row->yearly)
            ->map(fn ($row) => [
                'plan' => $row->name,
                'mrr' => Money::of($row->yearly, $currency)->dividedBy(12),
                'subscriptions' => (int) $row->subscriptions,
            ])->values()->when($addons, fn (Collection $rows) => $rows->push(['plan' => 'Add-ons', 'mrr' => Money::of((string) $addons, $currency)->dividedBy(12), 'subscriptions' => $this->addonBuyers($currency)]))->all();
    }

    /** @return Collection<int, \stdClass> */
    private function yearly(string ...$groups): Collection
    {
        return Subscription::query()
            ->toBase()
            ->join('plans', 'plans.id', '=', 'subscriptions.plan_id')
            ->join('tenants', 'tenants.id', '=', 'subscriptions.tenant_id')
            ->where('tenants.status', TenantStatus::Active->value)
            ->whereIn('subscriptions.status', array_map(fn ($s) => $s->value, SubscriptionStatus::paying()))
            ->where('subscriptions.amount', '>', 0)
            ->groupBy($groups)
            ->orderBy('subscriptions.currency')
            ->select($groups)
            ->selectRaw("SUM(CASE WHEN subscriptions.billing_interval = 'annual' THEN subscriptions.amount ELSE subscriptions.amount * 12 END) AS yearly")
            ->selectRaw('COUNT(*) AS subscriptions')
            ->get();
    }

    private function addonBuyers(string $currency): int
    {
        return DB::table('tenant_addons')->where('status', 'active')->where('auto_renew', true)->where('currency', $currency)->distinct()->count('tenant_id');
    }

    /** @return Collection<string, string> what active add-ons bring in a year, by currency */
    private function addons(): Collection
    {
        return DB::table('tenant_addons')->join('subscriptions', 'subscriptions.tenant_id', '=', 'tenant_addons.tenant_id')->join('tenants', 'tenants.id', '=', 'tenant_addons.tenant_id')
            ->where('tenants.status', TenantStatus::Active->value)->whereIn('subscriptions.status', array_map(fn ($s) => $s->value, SubscriptionStatus::paying()))
            ->where('tenant_addons.status', 'active')->where('tenant_addons.auto_renew', true)->whereIn('tenant_addons.price_type', ['monthly', 'annual'])
            ->groupBy('tenant_addons.currency')->selectRaw("tenant_addons.currency, SUM(tenant_addons.amount * tenant_addons.quantity * CASE WHEN price_type = 'annual' THEN 1 ELSE 12 END) as yearly")->pluck('yearly', 'currency');
    }
}
