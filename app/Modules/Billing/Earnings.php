<?php

namespace App\Modules\Billing;

use App\Core\Money\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the platform earned and spent, always in one currency. Revenue is what was invoiced without tax, counted on
 * the day an invoice was paid, less what was refunded, on the day of the refund. Received is money that really came in.
 */
class Earnings
{
    public function __construct(private readonly string $currency, private readonly CarbonInterface $from, private readonly CarbonInterface $until) {}

    /** @return list<string> currencies that have ever been paid, spent or invoiced */
    public static function currencies(): array
    {
        return DB::table('platform_invoices')->select('currency')->union(DB::table('platform_costs')->select('currency'))->orderBy('currency')->pluck('currency')->all();
    }

    /** @return array{received: Money, refunded: Money, net: Money} with tax, without credit */
    public function cash(): array
    {
        $in = $this->money($this->between(DB::table('platform_payments')->where('method', '!=', 'credit'), 'received_at')->sum('amount'));
        $out = $this->money($this->between(DB::table('platform_refunds')->whereNotNull('refunded_at'), 'refunded_at')->sum('amount'));

        return ['received' => $in, 'refunded' => $out, 'net' => $in->minus($out)];
    }

    /** @return list<array{label: string, received: Money}> */
    public function cashByMethod(): array
    {
        return $this->between(DB::table('platform_payments')->where('method', '!=', 'credit'), 'received_at')->groupBy('method')->selectRaw('method, SUM(amount) as amount')->orderByDesc('amount')->get()
            ->map(fn ($r) => ['label' => Models\PlatformPayment::METHODS[$r->method], 'received' => $this->money($r->amount)])->all();
    }

    /** @return array<string, Money> cash per month, "2026-06" => amount, without gaps */
    public function cashByMonth(): array
    {
        $month = fn (string $column) => "DATE_FORMAT({$column}, '%Y-%m')";
        $in = $this->between(DB::table('platform_payments')->where('method', '!=', 'credit'), 'received_at')->groupByRaw($month('received_at'))->selectRaw($month('received_at').' as m, SUM(amount) as amount')->pluck('amount', 'm');
        $out = $this->between(DB::table('platform_refunds')->whereNotNull('refunded_at'), 'refunded_at')->groupByRaw($month('refunded_at'))->selectRaw($month('refunded_at').' as m, SUM(amount) as amount')->pluck('amount', 'm');
        $months = [];

        for ($m = $this->from->copy()->startOfMonth(); $m->lessThan($this->until); $m = $m->copy()->addMonth()) {
            $key = $m->format('Y-m');
            $months[$key] = $this->money($in[$key] ?? 0)->minus($this->money($out[$key] ?? 0));
        }

        return $months;
    }

    public function revenue(): Money
    {
        return $this->sum($this->by('income'));
    }

    /** @return array<string, Money> recurring, one_time, usage */
    public function byIncome(): array
    {
        $rows = $this->by('income');

        return collect(['recurring', 'one_time', 'usage'])->mapWithKeys(fn (string $i) => [$i => $rows[$i] ?? $this->money(0)])->all();
    }

    /** @return array<int, Money> */
    public function byTenant(): array
    {
        return $this->by('tenant_id');
    }

    /** @return array<int, Money> without lines that belong to no add-on */
    public function byAddon(): array
    {
        return array_diff_key($this->by('addon_id'), ['' => 1]);
    }

    /** @return array<int, Money> */
    public function byPlan(): array
    {
        return array_diff_key($this->by('plan_id'), ['' => 1]);
    }

    /** Credit that admins gave without money for it. It paid invoices that count as revenue, so it is taken off here. */
    public function gifts(): Money
    {
        return $this->money($this->between(DB::table('tenant_credit_entries')->whereNull('invoice_id'), 'created_at')->sum('amount'));
    }

    /** @return array<string, Money> */
    public function costsByCategory(): array
    {
        return $this->costs()->groupBy('category')->selectRaw('category as k, SUM(amount) as amount')->orderByDesc('amount')->pluck('amount', 'k')->map(fn ($a) => $this->money($a))->all();
    }

    /** @return array<int, Money> */
    public function costsByAddon(): array
    {
        return $this->costs()->whereNotNull('addon_id')->groupBy('addon_id')->selectRaw('addon_id as k, SUM(amount) as amount')->pluck('amount', 'k')->map(fn ($a) => $this->money($a))->all();
    }

    /** @return array<int, Money> */
    public function costsByTenant(): array
    {
        return $this->costs()->whereNotNull('tenant_id')->groupBy('tenant_id')->selectRaw('tenant_id as k, SUM(amount) as amount')->pluck('amount', 'k')->map(fn ($a) => $this->money($a))->all();
    }

    public function cost(): Money
    {
        return $this->money($this->costs()->sum('amount'));
    }

    public function profit(): Money
    {
        return $this->revenue()->minus($this->gifts())->minus($this->cost());
    }

    /** Share of the revenue that is left, in percent, or null without revenue. */
    public static function margin(Money $revenue, Money $cost): ?float
    {
        return $revenue->isPositive() ? round(((float) $revenue->amount() - (float) $cost->amount()) / (float) $revenue->amount() * 100, 1) : null;
    }

    /** @return array<array-key, Money> */
    private function by(string $column): array
    {
        $earned = $this->between(DB::table('platform_invoice_lines as l')->join('platform_invoices as i', 'i.id', '=', 'l.invoice_id')->where('i.status', 'paid'), 'i.paid_at', 'i.currency')
            ->groupBy("l.{$column}")->selectRaw("l.{$column} as k, SUM(l.net) as amount")->get();
        $back = $this->between(DB::table('platform_refund_lines as r')->join('platform_refunds as f', 'f.id', '=', 'r.refund_id')->join('platform_invoice_lines as l', 'l.id', '=', 'r.line_id')->whereNotNull('f.refunded_at'), 'f.refunded_at', 'f.currency')
            ->groupBy("l.{$column}")->selectRaw("l.{$column} as k, -SUM(r.net) as amount")->get();

        return $earned->concat($back)->groupBy(fn ($r) => (string) $r->k)->map(fn (Collection $rows) => $rows->reduce(fn (Money $s, $r) => $s->plus($this->money($r->amount)), $this->money(0)))
            ->sortByDesc(fn (Money $m) => (float) $m->amount())->all();
    }

    private function costs(): Builder
    {
        return DB::table('platform_costs')->where('currency', $this->currency)->where('incurred_on', '>=', $this->from->toDateString())->where('incurred_on', '<', $this->until->toDateString());
    }

    private function between(Builder $query, string $column, string $currency = 'currency'): Builder
    {
        return $query->where($currency, $this->currency)->where($column, '>=', $this->from)->where($column, '<', $this->until);
    }

    private function money(string|int|float|null $amount): Money
    {
        return Money::of((string) ($amount ?? '0'), $this->currency);
    }

    /** @param  array<array-key, Money>  $parts */
    private function sum(array $parts): Money
    {
        return array_reduce($parts, fn (Money $s, Money $m) => $s->plus($m), $this->money(0));
    }
}
