<?php

namespace App\Modules\Billing;

use App\Core\Money\Money;
use App\Modules\Billing\Enums\SubscriptionStatus;
use App\Modules\Billing\Models\Subscription;
use App\Tenancy\Enums\TenantStatus;
use Illuminate\Support\Collection;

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

        foreach ($this->yearly('subscriptions.currency') as $row) {
            $arr = Money::of($row->yearly, $row->currency);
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
        return $this->yearly('subscriptions.currency', 'plans.name')
            ->where('currency', $currency)
            ->sortByDesc(fn ($row) => (float) $row->yearly)
            ->map(fn ($row) => [
                'plan' => $row->name,
                'mrr' => Money::of($row->yearly, $currency)->dividedBy(12),
                'subscriptions' => (int) $row->subscriptions,
            ])->values()->all();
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
}
