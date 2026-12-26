<?php

namespace App\Modules\Partners\Models;

use App\Core\Money\Money;
use App\Modules\Branches\Models\Branch;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** @property Carbon $earned_on */
class CommissionEntry extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $casts = ['base' => 'decimal:4', 'amount' => 'decimal:4', 'earned_on' => 'date', 'is_reversed' => 'boolean'];

    /** @return BelongsTo<Partner, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    /** @return BelongsTo<Shipment, $this> */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<PartnerStatement, $this> */
    public function statement(): BelongsTo
    {
        return $this->belongsTo(PartnerStatement::class);
    }

    public function money(string $column = 'amount'): Money
    {
        return Money::of($this->getAttribute($column), $this->currency);
    }
}
