<?php

namespace App\Modules\Finance;

use App\Core\Money\Money;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\Finance\Models\CashTransfer;
use App\Modules\Finance\Models\LedgerBalance;
use App\Modules\Riders\Models\Rider;
use App\Tenancy\TenantContext;
use Illuminate\Support\Collection;

/** What a rider carries for the company, and what the company owes the rider. */
class RiderCash
{
    public function __construct(private readonly Ledger $ledger, private readonly Accounts $accounts, private readonly TenantContext $context) {}

    /** @return array{held: Collection<string, covariant Collection<int, CashCollection>>, transfers: Collection<int, CashTransfer>, pay: Money, missing: Collection<int, LedgerBalance>} */
    public function of(Rider $rider): array
    {
        return [
            'held' => CashCollection::query()->with('shipment')->where('rider_id', $rider->id)->where('state', 'rider')->orderBy('id')->get()->groupBy('currency'),
            'transfers' => CashTransfer::query()->with('to', 'difference')->where('rider_id', $rider->id)->latest('id')->limit(15)->get(),
            'pay' => $this->ledger->balance('rider_pay', $this->context->tenantOrFail()->currency, $rider->id),
            'missing' => LedgerBalance::query()->with('account')->where('ledger_account_id', $this->accounts->get('rider_differences')->id)->where('party_id', $rider->id)->where('amount', '>', 0)->orderBy('currency')->get(),
        ];
    }
}
