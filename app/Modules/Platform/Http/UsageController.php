<?php

namespace App\Modules\Platform\Http;

use App\Modules\Billing\Entitlements;
use App\Modules\Billing\FeatureCatalogue;
use App\Tenancy\Enums\TenantStatus;
use App\Tenancy\Models\Tenant;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** How much companies use the platform, who will soon need more, and who has stopped. */
class UsageController
{
    private const QUIET_DAYS = 14;

    private const NEAR = 0.8;

    public function __invoke(Request $request, Entitlements $entitlements): View
    {
        $days = (int) ($request->validate(['days' => ['nullable', 'in:7,30,90']])['days'] ?? 30);
        $from = now()->subDays($days)->toDateString();
        $sums = 'SUM(shipments) as shipments, SUM(delivered) as delivered, SUM(api_requests) as api_requests, MAX(people) as people';
        $now = DB::table('tenant_usage_days')->where('day', '>=', $from)->groupBy('tenant_id')->selectRaw("tenant_id, {$sums}")->get()->keyBy('tenant_id');
        $before = DB::table('tenant_usage_days')->where('day', '>=', now()->subDays($days * 2)->toDateString())->where('day', '<', $from)->groupBy('tenant_id')->selectRaw('tenant_id, SUM(shipments) as shipments')->pluck('shipments', 'tenant_id');
        $byDay = DB::table('tenant_usage_days')->where('day', '>=', $from)->groupBy('day')->selectRaw('day, SUM(shipments) as n')->pluck('n', 'day');
        $companies = Tenant::query()->where('status', TenantStatus::Active)->with('subscription.plan')->orderBy('name')->paginate(50)->withQueryString();

        return view('platform.usage', [
            'days' => $days, 'companies' => $companies, 'now' => $now, 'before' => $before, 'totals' => ['shipments' => $now->sum('shipments'), 'delivered' => $now->sum('delivered'), 'api_requests' => $now->sum('api_requests')],
            'chart' => collect(range($days, 1))->map(fn (int $d) => now()->subDays($d))->map(fn ($d) => ['label' => $d->format('j M'), 'value' => (int) ($byDay[$d->toDateString()] ?? 0)])->all(),
            'near' => $this->nearLimit($entitlements), 'quiet' => $this->quiet(),
        ]);
    }

    /** @return list<array{tenant: Tenant, feature: string, used: int, limit: int}> */
    private function nearLimit(Entitlements $entitlements): array
    {
        $near = [];

        // Only companies whose plan has limits at all are worked through, and the result is the same for everybody.
        foreach (cache()->remember('platform:near-limit', 600, function () use ($entitlements) {
            $found = [];
            Tenant::query()->where('status', TenantStatus::Active)->whereHas('subscription', fn ($q) => $q->whereIn('status', ['trialing', 'active', 'grace']))->chunkById(200, function ($tenants) use ($entitlements, &$found) {
                foreach ($tenants as $tenant) {
                    foreach (FeatureCatalogue::all() as $key => $feature) {
                        $limit = $feature['type'] === 'limit' ? $entitlements->value($tenant, $key) : null;
                        $used = $limit ? $entitlements->usage($tenant, $key) : null;

                        if ($limit && $used !== null && $used >= $limit * self::NEAR) {
                            $found[] = ['id' => $tenant->id, 'feature' => $feature['label'], 'used' => $used, 'limit' => $limit];
                        }
                    }
                }
            });

            return $found;
        }) as $row) {
            $near[] = $row;
        }

        $tenants = Tenant::query()->whereIn('id', array_column($near, 'id'))->get()->keyBy('id');

        return collect($near)->filter(fn (array $r) => isset($tenants[$r['id']]))->map(fn (array $r) => ['tenant' => $tenants[$r['id']], 'feature' => $r['feature'], 'used' => $r['used'], 'limit' => $r['limit']])
            ->sortByDesc(fn (array $r) => $r['used'] / $r['limit'])->take(20)->values()->all();
    }

    /** @return list<array{tenant: Tenant, last: string|null, paying: bool}> companies without any shipment for two weeks */
    private function quiet(): array
    {
        $active = DB::table('tenant_usage_days')->where('day', '>=', now()->subDays(self::QUIET_DAYS)->toDateString())->where('shipments', '>', 0)->distinct()->pluck('tenant_id');
        $tenants = Tenant::query()->with('subscription')->where('status', TenantStatus::Active)->where('approved_at', '<', now()->subDays(self::QUIET_DAYS))->whereNotIn('id', $active)
            ->whereHas('subscription', fn ($q) => $q->whereIn('status', ['trialing', 'active', 'grace']))->orderBy('approved_at')->limit(20)->get();
        $last = DB::table('tenant_usage_days')->whereIn('tenant_id', $tenants->pluck('id'))->where('shipments', '>', 0)->groupBy('tenant_id')->selectRaw('tenant_id, MAX(day) as day')->pluck('day', 'tenant_id');

        return $tenants->map(fn (Tenant $t) => ['tenant' => $t, 'last' => $last[$t->id] ?? null, 'paying' => (bool) $t->subscription?->price()->isPositive()])->all();
    }
}
