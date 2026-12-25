<?php

namespace App\Modules\Carriers\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Carriers\CarrierAdapter;
use App\Modules\Carriers\CarrierCatalogue;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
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

    public function adapter(): CarrierAdapter
    {
        return CarrierCatalogue::adapter($this->carrier);
    }
}
