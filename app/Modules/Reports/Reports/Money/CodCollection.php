<?php

namespace App\Modules\Reports\Reports\Money;

use App\Modules\Finance\Models\CashCollection;
use App\Modules\Reports\ReportFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class CodCollection extends RecordReport
{
    public function key(): string
    {
        return 'cod-collection';
    }

    public function title(): string
    {
        return 'COD collection';
    }

    public function text(): string
    {
        return 'Cash taken for merchants and other senders in the period, and where it is now.';
    }

    public function permission(): string
    {
        return 'cash.view';
    }

    public function narrows(): array
    {
        return ['branch', 'merchant', 'rider'];
    }

    public function perRider(): bool
    {
        return true;
    }

    public function columns(): array
    {
        return ['number' => ['Shipment'], 'merchant' => ['Merchant'], 'rider' => ['Rider'], 'at' => ['Collected', 'time'], 'cod' => ['COD', 'money'], 'charges' => ['Charges', 'money'], 'state' => ['Where']];
    }

    public function summary(ReportFilters $filters): array
    {
        return ['Collections' => $this->count($filters), 'COD' => $this->sum($filters, 'cod_amount'), 'Charges' => $this->sum($filters, 'charge_amount'), 'Together' => $this->sum($filters, 'amount')];
    }

    protected function query(ReportFilters $filters): Builder
    {
        return $filters->during(CashCollection::query(), 'collected_at')->with('shipment.merchant', 'rider.user')->where('cod_amount', '>', 0)->where('state', '!=', 'reversed')
            ->whereIn('branch_id', $filters->branches()->select('id'))->when($filters->merchantId !== null, fn ($q) => $q->where('merchant_id', $filters->merchantId))->when($filters->riderId !== null, fn ($q) => $q->where('rider_id', $filters->riderId));
    }

    /** @param  CashCollection  $record */
    protected function row(Model $record): array
    {
        return [
            '_ulid' => $record->shipment->ulid, 'number' => $record->shipment->tracking_no, '_merchant' => $record->shipment->merchant?->ulid, 'merchant' => $record->shipment->merchant->business_name ?? $record->shipment->sender_name, 'rider' => $record->rider?->user->name,
            'at' => $record->collected_at, 'cod' => $record->money('cod_amount'), 'charges' => $record->money('charge_amount'), 'state' => __(CashCollection::STATES[$record->state][0]),
        ];
    }
}
