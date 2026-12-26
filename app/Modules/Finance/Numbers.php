<?php

namespace App\Modules\Finance;

use App\Modules\Shipments\TrackingNumbers;
use App\Tenancy\TenantContext;

/** Document numbers such as INV26000042. Taken inside the transaction, so a document that fails leaves no gap. */
class Numbers
{
    private const PREFIX = ['invoice' => 'INV', 'credit_note' => 'CRN', 'debit_note' => 'DBN', 'payment' => 'PAY', 'payout' => 'OUT', 'settlement' => 'SET', 'batch' => 'BAT', 'cash' => 'CSH', 'expense' => 'EXP', 'statement' => 'PST', 'ticket' => 'TIC', 'claim' => 'CLM'];

    public function __construct(private readonly TrackingNumbers $numbers, private readonly TenantContext $context) {}

    public function next(string $of): string
    {
        return TrackingNumbers::format(self::PREFIX[$of].'{YY}{SEQ:6}', $this->numbers->reserve($of, 1), '', now($this->context->tenantOrFail()->timezone));
    }
}
