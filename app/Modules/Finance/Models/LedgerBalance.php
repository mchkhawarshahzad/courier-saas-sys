<?php

namespace App\Modules\Finance\Models;

use App\Core\Money\Money;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Debits minus credits of one account, party and currency. Written by Ledger only. */
class LedgerBalance extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['amount' => 'decimal:4', 'base_amount' => 'decimal:4'];

    /** Seen from the side of the account: money in a till and a debt are both above zero. */
    public function money(): Money
    {
        $money = Money::of($this->amount, $this->currency);

        return $this->account->isDebit() ? $money : Money::zero($this->currency)->minus($money);
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'ledger_account_id');
    }
}
