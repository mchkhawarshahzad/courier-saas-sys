<?php

namespace App\Modules\Finance\Models;

use App\Core\Support\HasPublicId;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class LedgerAccount extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    protected $attributes = ['is_active' => true];

    public const TYPES = ['asset' => 'Assets', 'liability' => 'Liabilities', 'equity' => 'Equity', 'income' => 'Income', 'expense' => 'Expenses'];

    protected $casts = ['is_active' => 'boolean'];

    /** Whether debits raise it. */
    public function isDebit(): bool
    {
        return in_array($this->type, ['asset', 'expense'], true);
    }
}
