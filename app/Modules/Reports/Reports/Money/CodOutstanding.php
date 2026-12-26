<?php

namespace App\Modules\Reports\Reports\Money;

use App\Core\Money\Money;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\Finance\Models\Settlement;
use App\Modules\Finance\Models\SettlementItem;
use App\Modules\Reports\ReportFilters;
use App\Modules\Reports\Reports\ListReport;
use Carbon\CarbonImmutable;

class CodOutstanding extends ListReport
{
    use Totals;

    public function key(): string
    {
        return 'cod-outstanding';
    }

    public function title(): string
    {
        return 'COD outstanding';
    }

    public function text(): string
    {
        return 'What each merchant waits for now: cash that receivers still have to pay, collected cash that is not settled, and settlements that are not paid.';
    }

    public function permission(): string
    {
        return 'settlements.view';
    }

    public function usesPeriod(): bool
    {
        return false;
    }

    public function narrows(): array
    {
        return ['merchant'];
    }

    public function columns(): array
    {
        return ['merchant' => ['Merchant'], 'expected' => ['To be collected', 'money'], 'riders' => ['With riders', 'money'], 'partners' => ['With partners', 'money'], 'branches' => ['At branches', 'money'], 'ready' => ['Received', 'money'], 'open' => ['Not settled', 'money'], 'approved' => ['Settled, not paid', 'money'], 'total' => ['Owed', 'money'], 'oldest' => ['Oldest', 'time']];
    }

    public function summary(ReportFilters $filters): array
    {
        $rows = collect($this->all($filters));

        return ['Merchants' => $rows->unique('_merchant')->count(), 'To be collected' => $this->total($rows->pluck('expected')), 'Not settled' => $this->total($rows->pluck('open')), 'Settled, not paid' => $this->total($rows->pluck('approved')), 'Owed' => $this->total($rows->pluck('total'))];
    }

    protected function all(ReportFilters $filters): array
    {
        $merchants = $filters->merchants()->orderBy('business_name')->get()->keyBy('id');
        $owed = $this->lines(['cod_payable', 'settlements_payable'])->whereIn('l.party_id', $merchants->keys())->groupBy('l.party_id', 'l.currency')
            ->selectRaw("l.party_id, l.currency, SUM(IF(a.purpose = 'cod_payable', l.credit - l.debit, 0)) as open, SUM(IF(a.purpose = 'settlements_payable', l.credit - l.debit, 0)) as approved")->havingRaw('open <> 0 OR approved <> 0')->get()->keyBy(fn ($r) => "{$r->party_id}.{$r->currency}");
        $expected = CashCollection::expected()->toBase()->whereIn('merchant_id', $merchants->keys())->groupBy('merchant_id', 'currency')->selectRaw('merchant_id, currency, SUM(cod_amount) as amount')->get()->keyBy(fn ($r) => "{$r->merchant_id}.{$r->currency}");
        $places = CashCollection::query()->toBase()->whereIn('merchant_id', $merchants->keys())->where('state', '!=', 'reversed')->whereNotIn('id', SettlementItem::query()->select('cash_collection_id')->whereNotNull('cash_collection_id')->where('is_void', false)->whereIn('settlement_id', Settlement::query()->select('id')->whereIn('status', ['approved', 'part_paid', 'completed'])))
            ->groupBy('merchant_id', 'currency')->selectRaw("merchant_id, currency, SUM(IF(state IN ('rider', 'handed'), cod_amount, 0)) as riders, SUM(IF(state = 'partner', cod_amount, 0)) as partners, SUM(IF(state IN ('branch', 'transit'), cod_amount, 0)) as branches, SUM(IF(state = 'reconciled', cod_amount, 0)) as ready, MIN(collected_at) as oldest")->get()->keyBy(fn ($r) => "{$r->merchant_id}.{$r->currency}");

        return $owed->keys()->merge($expected->keys())->unique()->map(function (string $key) use ($merchants, $places, $owed, $expected) {
            [$id, $currency] = explode('.', $key);
            [$r, $p, $merchant] = [$owed->get($key), $places->get($key), $merchants[(int) $id]];
            $m = fn ($v) => Money::of((string) ($v ?? '0'), $currency);

            return ['_merchant' => $merchant->ulid, 'merchant' => $merchant->business_name, 'expected' => $m($expected->get($key)?->amount), 'riders' => $m($p?->riders), 'partners' => $m($p?->partners), 'branches' => $m($p?->branches), 'ready' => $m($p?->ready), 'open' => $m($r?->open), 'approved' => $m($r?->approved), 'total' => $m($r?->open)->plus($m($r?->approved)), 'oldest' => isset($p->oldest) ? CarbonImmutable::parse($p->oldest) : null];
        })->sortBy('merchant')->values()->all();
    }
}
