<?php

namespace App\Modules\Platform\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Billing\Earnings;
use App\Modules\Billing\Invoicing;
use App\Modules\Billing\Models\Addon;
use App\Modules\Billing\Models\Plan;
use App\Modules\Billing\Models\PlatformCost;
use App\Tenancy\Models\Tenant;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** What the platform earns, spends and keeps. */
class MoneyController
{
    public const PERIODS = ['this_month' => 'This month', 'last_month' => 'Last month', 'quarter' => 'This quarter', 'year' => 'This year', '12_months' => 'Last 12 months', 'last_year' => 'Last year'];

    public function index(Request $request): View
    {
        $period = $request->validate(['period' => ['nullable', Rule::in(array_keys(self::PERIODS))]])['period'] ?? '12_months';
        [$from, $until] = self::span($period);
        $currencies = Earnings::currencies();
        $currency = in_array($request->query('currency'), $currencies, true) ? (string) $request->query('currency') : ($currencies[0] ?? null);

        if ($currency === null) {
            return view('platform.money.index', ['currency' => null, 'period' => $period]);
        }

        $e = new Earnings($currency, $from, $until);
        $addonCosts = $e->costsByAddon();
        $tenantCosts = $e->costsByTenant();
        $tenants = $e->byTenant() + array_map(fn () => Money::zero($currency), $tenantCosts);
        $addons = $e->byAddon() + array_map(fn () => Money::zero($currency), $addonCosts);

        return view('platform.money.index', [
            'currency' => $currency, 'currencies' => $currencies, 'period' => $period, 'from' => $from, 'until' => $until->copy()->subDay(), 'e' => $e, 'cash' => $e->cash(),
            'tenants' => array_slice($tenants, 0, 50, true), 'tenantNames' => Tenant::query()->whereIn('id', array_keys($tenants))->get()->keyBy('id'), 'tenantCosts' => $tenantCosts,
            'addons' => $addons, 'addonNames' => Addon::query()->whereIn('id', array_keys($addons))->get()->keyBy('id'), 'addonCosts' => $addonCosts,
            'plans' => $e->byPlan(), 'planNames' => Plan::query()->pluck('name', 'id'),
        ]);
    }

    public function costs(Request $request): View
    {
        $f = $request->validate(['category' => ['nullable', Rule::in(array_keys(PlatformCost::CATEGORIES))], 'kind' => ['nullable', 'in:typed,provider']]);

        return view('platform.money.costs', [
            'filters' => $f, 'costs' => PlatformCost::query()->with(['addon', 'tenant'])->when($f['category'] ?? null, fn ($q, $c) => $q->where('category', $c))->when($f['kind'] ?? null, fn ($q, $k) => $q->where('kind', $k))
                ->where('quantity', '!=', 0)->latest('incurred_on')->latest('id')->paginate(40)->withQueryString(),
            'reversed' => PlatformCost::query()->whereNotNull('reverses_id')->pluck('reverses_id')->flip(),
        ]);
    }

    public function addCost(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['category' => ['required', Rule::in(array_keys(PlatformCost::CATEGORIES))], 'provider' => ['nullable', 'string', 'max:80'], 'description' => ['required', 'string', 'max:255'], 'currency' => ['required', Rule::in(config('platform.currencies'))],
            'amount' => ['required', InvoiceController::AMOUNT, 'not_regex:/^0+(\.0+)?$/'], 'incurred_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today']]);
        $cost = PlatformCost::create([...$data, 'kind' => 'typed', 'recorded_by' => Invoicing::actor()]);
        $audit->record('cost.added', "Added a cost of {$cost->money()}: {$cost->description}", $cost, [], $data);

        return back()->with('status', 'Cost added.');
    }

    public function reverseCost(PlatformCost $cost, AuditLogger $audit): RedirectResponse
    {
        DB::transaction(function () use ($cost, $audit) {
            PlatformCost::query()->whereKey($cost->id)->lockForUpdate()->first();

            if ($cost->kind !== 'typed' || $cost->reverses_id !== null || PlatformCost::query()->where('reverses_id', $cost->id)->exists()) {
                throw new DomainRuleViolation('Only a cost that was typed in can be reversed, and only once.');
            }

            $back = PlatformCost::create([...$cost->only(['category', 'provider', 'currency']), 'description' => mb_substr("Reversal: {$cost->description}", 0, 255), 'kind' => 'typed', 'quantity' => -1, 'amount' => $cost->money()->negated()->amount(), 'incurred_on' => $cost->incurred_on->toDateString(), 'reverses_id' => $cost->id, 'recorded_by' => Invoicing::actor()]);
            $audit->record('cost.reversed', "Reversed a cost of {$cost->money()}: {$cost->description}", $back);
        });

        return back()->with('status', 'Cost reversed.');
    }

    /** @return array{0: Carbon, 1: Carbon} from, and the first moment after */
    public static function span(string $period): array
    {
        $month = now()->startOfMonth();

        return match ($period) {
            'this_month' => [$month, $month->copy()->addMonth()],
            'last_month' => [$month->copy()->subMonth(), $month],
            'quarter' => [now()->startOfQuarter(), now()->startOfQuarter()->addMonths(3)],
            'year' => [now()->startOfYear(), now()->startOfYear()->addYear()],
            'last_year' => [now()->startOfYear()->subYear(), now()->startOfYear()],
            default => [$month->copy()->subMonths(11), $month->copy()->addMonth()],
        };
    }
}
