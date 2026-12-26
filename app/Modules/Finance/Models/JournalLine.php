<?php

namespace App\Modules\Finance\Models;

use App\Modules\Branches\Models\Branch;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class JournalLine extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['debit' => 'decimal:4', 'credit' => 'decimal:4', 'base_debit' => 'decimal:4', 'base_credit' => 'decimal:4'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A posted line cannot be changed. Reverse the entry.'));
        static::deleting(fn () => throw new LogicException('A posted line cannot be deleted. Reverse the entry.'));
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'ledger_account_id');
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
