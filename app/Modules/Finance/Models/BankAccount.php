<?php

namespace App\Modules\Finance\Models;

use App\Core\Support\HasPublicId;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** An account of the company at a bank. */
class BankAccount extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    protected $attributes = ['is_active' => true];

    protected $casts = ['is_active' => 'boolean', 'account_number' => 'encrypted'];

    public function title(): string
    {
        return "{$this->name} · {$this->currency}";
    }
}
