<?php

namespace App\Modules\Finance;

use App\Core\Money\Money;
use App\Core\Support\Period;
use App\Modules\Merchants\Models\Merchant;
use App\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Everything between the company and one merchant in one currency. Above zero the company owes the merchant.
 * Steps that only move an amount from one account to another, such as an invoice for known charges, leave it as it is.
 */
class Statement
{
    public const TEXTS = [
        'charge.charged' => 'Charge', 'charge.undone' => 'Charge taken back', 'collection.collected' => 'Cash collected', 'collection.undone' => 'Collection corrected', 'payment.received' => 'Payment received', 'payment.compensation' => 'Compensation', 'payment.withdrawn' => 'Compensation taken back', 'payment.reversed' => 'Payment reversed',
        'payout.paid' => 'Paid out', 'settlement.approved' => 'Adjustment in a settlement', 'invoice.issued' => 'Credit or debit note', 'entry.reversal' => 'Reversal',
    ];

    public function __construct(private readonly TenantContext $context) {}

    /** @return list<string> currencies in which anything was ever posted, the merchant's own first */
    public function currencies(Merchant $merchant): array
    {
        $own = $merchant->currency ?? $this->context->tenantOrFail()->currency;

        return array_values(array_unique([$own, ...DB::table('ledger_balances')->where('tenant_id', $merchant->tenant_id)->where('party_type', 'merchant')->where('party_id', $merchant->id)->orderBy('currency')->distinct()->pluck('currency')]));
    }

    public function balance(Merchant $merchant, string $currency, ?string $before = null): Money
    {
        return Money::of((string) ($this->lines($merchant, $currency)->when($before, fn ($q) => $q->where('e.entry_date', '<', $before))->sum(DB::raw('l.credit - l.debit')) ?: '0'), $currency);
    }

    /** @return array{opening: Money, rows: list<array{date: string, text: string, reference: string, amount: Money, balance: Money}>, closing: Money} */
    public function of(Merchant $merchant, string $currency, Period $period): array
    {
        $opening = $balance = $this->balance($merchant, $currency, $period->from->toDateString());
        $entries = $this->lines($merchant, $currency)->whereBetween('e.entry_date', [$period->from->toDateString(), $period->to->toDateString()])
            ->groupBy('e.id', 'e.entry_date', 'e.source_type', 'e.source_id', 'e.purpose')->havingRaw('SUM(l.credit - l.debit) <> 0')->orderBy('e.entry_date')->orderBy('e.id')
            ->selectRaw('e.entry_date, e.source_type, e.source_id, e.purpose, SUM(l.credit - l.debit) as amount')->get();
        $names = $this->references($merchant->tenant_id, $entries);
        $rows = $entries->toBase()->map(function (\stdClass $e) use (&$balance, $currency, $names) {
            $amount = Money::of($e->amount, $currency);
            $balance = $balance->plus($amount);

            return ['date' => $e->entry_date, 'text' => __(self::TEXTS["{$e->source_type}.{$e->purpose}"] ?? 'Entry'), 'reference' => $names["{$e->source_type}.{$e->source_id}"] ?? '', 'amount' => $amount, 'balance' => $balance];
        });

        return ['opening' => $opening, 'rows' => array_values($rows->all()), 'closing' => $balance];
    }

    private function lines(Merchant $merchant, string $currency): Builder
    {
        return DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('l.tenant_id', $merchant->tenant_id)->where('l.party_type', 'merchant')->where('l.party_id', $merchant->id)->where('l.currency', $currency);
    }

    /**
     * The numbers people know the entries by.
     *
     * @param  Collection<int, \stdClass>  $entries
     * @return array<string, string>
     */
    private function references(int $tenantId, Collection $entries): array
    {
        $names = [];

        foreach ($entries->groupBy('source_type') as $type => $of) {
            $ids = $of->pluck('source_id')->unique();
            $table = ['charge' => 'merchant_charges', 'collection' => 'cash_collections', 'payment' => 'payments', 'payout' => 'payouts', 'settlement' => 'settlements', 'invoice' => 'invoices', 'entry' => 'journal_entries'][$type] ?? null;

            if ($table === null) {
                continue;
            }

            $found = in_array($type, ['charge', 'collection'], true)
                ? DB::table("{$table} as t")->join('shipments as s', 's.id', '=', 't.shipment_id')->where('t.tenant_id', $tenantId)->whereIn('t.id', $ids)->pluck('s.tracking_no', 't.id')
                : DB::table($table)->where('tenant_id', $tenantId)->whereIn('id', $ids)->pluck('number', 'id');

            foreach ($found as $id => $number) {
                $names["{$type}.{$id}"] = (string) $number;
            }
        }

        return $names;
    }
}
