<?php

namespace App\Modules\Platform\Http;

use App\Core\Audit\AuditLog;
use App\Modules\Billing\Enums\SubscriptionStatus;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Billing\RecurringRevenue;
use App\Tenancy\Enums\TenantStatus;
use App\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class DashboardController
{
    private const WEEKS = 12;

    public function __invoke(Request $request, RecurringRevenue $revenue): View
    {
        $byCurrency = $revenue->byCurrency();
        $currency = (string) $request->query('currency');
        $currency = isset($byCurrency[$currency]) ? $currency : (string) (array_key_first($byCurrency) ?? '');

        return view('platform.dashboard', [
            'counts' => Tenant::query()->toBase()->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status'),
            'trials' => $this->activeSubscriptions()->where('status', SubscriptionStatus::Trialing)->count(),
            'revenue' => $byCurrency,
            'currency' => $currency,
            'byPlan' => $currency ? $revenue->byPlan($currency) : [],
            'signups' => $this->signupsPerWeek(),
            'pending' => Tenant::query()->with('requestedPlan')->where('status', TenantStatus::Pending)->oldest()->limit(5)->get(),
            'ending' => $this->activeSubscriptions()->with(['tenant', 'plan'])
                ->where(fn ($q) => $q->where('status', SubscriptionStatus::Grace)
                    ->orWhere(fn ($q) => $q->whereIn('status', [SubscriptionStatus::Trialing, SubscriptionStatus::Active])->where('amount', '>', 0)->where('current_period_end', '<=', now()->addDays(7))))
                ->orderBy('current_period_end')->limit(8)->get(),
            'activity' => AuditLog::query()->with('tenant')->latest('id')->limit(8)->get(),
        ]);
    }

    /** @return Builder<Subscription> */
    private function activeSubscriptions(): Builder
    {
        return Subscription::query()->whereHas('tenant', fn ($q) => $q->where('status', TenantStatus::Active));
    }

    /** @return list<array{label: string, value: int}> Monday-based weeks, including empty ones */
    private function signupsPerWeek(): array
    {
        $first = now()->startOfWeek(Carbon::MONDAY)->subWeeks(self::WEEKS - 1);
        $counts = Tenant::query()->toBase()->where('created_at', '>=', $first)
            ->selectRaw('DATE(DATE_SUB(created_at, INTERVAL WEEKDAY(created_at) DAY)) AS week, COUNT(*) AS n')
            ->groupBy('week')->pluck('n', 'week');

        return array_map(function (int $i) use ($first, $counts) {
            $week = $first->copy()->addWeeks($i);

            return ['label' => $week->format('j M'), 'value' => (int) ($counts[$week->toDateString()] ?? 0)];
        }, range(0, self::WEEKS - 1));
    }
}
