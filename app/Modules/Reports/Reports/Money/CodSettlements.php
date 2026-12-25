<?php

namespace App\Modules\Reports\Reports\Money;

use App\Modules\Finance\Models\Settlement;
use App\Modules\Reports\ReportFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class CodSettlements extends RecordReport
{
    public function key(): string
    {
        return 'cod-settlements';
    }

    public function title(): string
    {
        return 'COD settlements';
    }

    public function text(): string
    {
        return 'Settlements prepared in the period, with what was kept back and what was paid.';
    }

    public function permission(): string
    {
        return 'settlements.view';
    }

    public function narrows(): array
    {
        return ['merchant'];
    }

    public function columns(): array
    {
        return ['document' => ['Settlement'], 'merchant' => ['Merchant'], 'at' => ['Prepared', 'time'], 'gross' => ['Collected', 'money'], 'deductions' => ['Kept back', 'money'], 'net' => ['To pay', 'money'], 'paid' => ['Paid', 'money'], 'state' => ['State']];
    }

    public function summary(ReportFilters $filters): array
    {
        return ['Settlements' => $this->count($filters), 'Collected' => $this->sum($filters, 'gross'), 'Kept back' => $this->sum($filters, 'deductions'), 'To pay' => $this->sum($filters, 'net'), 'Paid' => $this->sum($filters, 'paid')];
    }

    protected function query(ReportFilters $filters): Builder
    {
        return $filters->during(Settlement::query(), 'created_at')->with('merchant')->where('status', '!=', 'void')->whereIn('merchant_id', $filters->merchants()->select('id'));
    }

    /** @param  Settlement  $record */
    protected function row(Model $record): array
    {
        return ['document' => $record->number, '_merchant' => $record->merchant->ulid, 'merchant' => $record->merchant->business_name, 'at' => $record->created_at, 'gross' => $record->money('gross'), 'deductions' => $record->money('deductions'), 'net' => $record->money('net'), 'paid' => $record->money('paid'), 'state' => __(Settlement::STATES[$record->status][0])];
    }
}
