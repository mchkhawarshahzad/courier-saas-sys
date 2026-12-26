<?php

namespace App\Modules\Billing\Models;

use App\Core\Money\Money;
use App\Core\Support\HasPublicId;
use App\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What running the platform costs. Provider costs are counted from use; others are typed in and corrected by a counter entry.
 *
 * @property Carbon $incurred_on
 */
class PlatformCost extends Model
{
    use HasPublicId;

    public const CATEGORIES = ['providers' => 'Providers', 'hosting' => 'Servers and storage', 'messages' => 'Email, SMS and WhatsApp', 'payments' => 'Payment fees', 'people' => 'People', 'marketing' => 'Marketing', 'other' => 'Other'];

    protected $guarded = [];

    protected $casts = ['quantity' => 'integer', 'amount' => 'decimal:4', 'incurred_on' => 'date'];

    /** @return BelongsTo<Addon, $this> */
    public function addon(): BelongsTo
    {
        return $this->belongsTo(Addon::class);
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function money(string $column = 'amount'): Money
    {
        return Money::of((string) $this->getAttribute($column), (string) $this->currency);
    }
}
