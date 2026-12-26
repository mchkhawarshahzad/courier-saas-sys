<?php

namespace App\Modules\Reports\Reports\Money;

use App\Core\Money\Money;
use App\Modules\Finance\Accounts;
use App\Modules\Reports\ReportFilters;
use App\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Shared by the financial reports: lines of the ledger, and sums per currency. */
trait Totals
{
    public function permission(): ?string
    {
        return 'finance.view';
    }

    /**
     * Lines with their entry and account, for the accounts of these purposes.
     *
     * @param  list<string>  $purposes
     */
    protected function lines(array $purposes = []): Builder
    {
        return DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->join('ledger_accounts as a', 'a.id', '=', 'l.ledger_account_id')
            ->where('l.tenant_id', app(TenantContext::class)->idOrFail())->when($purposes, fn ($q) => $q->whereIn('a.id', array_map(fn ($p) => app(Accounts::class)->get($p)->id, $purposes)));
    }

    /** Entries carry the day in the company's own time zone. */
    protected function within(Builder $lines, ReportFilters $filters): Builder
    {
        return $lines->whereBetween('e.entry_date', [$filters->period->from->toDateString(), $filters->period->to->toDateString()]);
    }

    protected function base(string|int|null $amount = '0'): Money
    {
        return Money::of((string) ($amount ?? '0'), app(TenantContext::class)->tenantOrFail()->currency);
    }

    /** @param  iterable<Money|null>  $amounts */
    protected function total(iterable $amounts): string
    {
        $sums = [];

        foreach ($amounts as $amount) {
            if ($amount !== null) {
                $sums[$amount->currency] = isset($sums[$amount->currency]) ? $sums[$amount->currency]->plus($amount) : $amount;
            }
        }

        $parts = array_filter($sums, fn (Money $m) => ! $m->isZero());

        return implode(' + ', array_map(fn (Money $m) => $m->format(), $parts ?: ($sums ? [reset($sums)] : [$this->base()])));
    }
}
