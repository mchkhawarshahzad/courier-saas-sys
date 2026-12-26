<?php

namespace App\Modules\Reports\Reports\Money;

use App\Core\Money\Money;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Reports\ReportFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Invoices extends RecordReport
{
    public function key(): string
    {
        return 'invoices';
    }

    public function title(): string
    {
        return 'Invoices';
    }

    public function text(): string
    {
        return 'Invoices, credit notes and debit notes issued in the period. Credit notes count below zero.';
    }

    public function permission(): string
    {
        return 'invoices.view';
    }

    public function narrows(): array
    {
        return ['merchant'];
    }

    private const SIGN = "IF(kind = 'credit_note', -1, 1)";

    public function columns(): array
    {
        return ['document' => ['Number'], 'kind' => ['Kind'], 'merchant' => ['Merchant'], 'issued' => ['Issued', 'date'], 'due' => ['Due', 'date'], 'net' => ['Net', 'money'], 'tax' => ['Tax', 'money'], 'total' => ['Total', 'money'], 'open' => ['Open', 'money'], 'state' => ['State']];
    }

    public function summary(ReportFilters $filters): array
    {
        return ['Documents' => $this->count($filters), 'Net' => $this->sum($filters, 'net * '.self::SIGN), 'Tax' => $this->sum($filters, 'tax * '.self::SIGN), 'Total' => $this->sum($filters, 'total * '.self::SIGN), 'Open' => $this->sum($filters, "IF(kind = 'credit_note', 0, total - settled)")];
    }

    protected function query(ReportFilters $filters): Builder
    {
        return Invoice::query()->with('merchant')->whereBetween('issued_on', [$filters->period->from->toDateString(), $filters->period->to->toDateString()])->whereIn('merchant_id', $filters->merchants()->select('id'));
    }

    /** @param  Invoice  $record */
    protected function row(Model $record): array
    {
        $m = fn (string $c) => $record->kind === 'credit_note' ? Money::zero($record->currency)->minus($record->money($c)) : $record->money($c);

        return ['document' => $record->number, 'kind' => __(Invoice::KINDS[$record->kind]), '_merchant' => $record->merchant->ulid, 'merchant' => $record->merchant->business_name, 'issued' => $record->issued_on->toDateString(), 'due' => $record->due_on?->toDateString(), 'net' => $m('net'), 'tax' => $m('tax'), 'total' => $m('total'), 'open' => $record->open(), 'state' => __($record->state()[0])];
    }
}
