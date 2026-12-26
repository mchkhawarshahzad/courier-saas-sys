<?php

namespace App\Modules\Carriers\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Carriers\CarrierAdapter;
use App\Modules\Carriers\CarrierCatalogue;
use App\Modules\Partners\Models\Partner;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An account of the company at another carrier.
 *
 * @property array<string, string> $credentials
 * @property Carbon|null $checked_at
 */
class CarrierAccount extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    protected $hidden = ['credentials'];

    protected $attributes = ['is_active' => false];

    protected $casts = ['credentials' => 'encrypted:array', 'is_active' => 'boolean', 'checked_at' => 'datetime'];

    /** @return BelongsTo<Partner, $this> who settles cash and charges */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function can(string $what): bool
    {
        return in_array($what, CarrierCatalogue::ALL[$this->carrier]::CAN, true);
    }

    public function adapter(): CarrierAdapter
    {
        return CarrierCatalogue::adapter($this->carrier);
    }

    /** Nothing that is booked with it is really carried. */
    public function isTest(): bool
    {
        return ($this->credentials['system'] ?? null) === 'test';
    }
}
