<?php

namespace App\Modules\Pricing\Models;

use App\Core\Support\HasPublicId;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $valid_from
 * @property Carbon|null $valid_to
 */
class TaxRate extends Model
{
    use BelongsToTenant, HasPublicId;

    public const APPLIES = ['all' => 'All shipments', 'domestic' => 'Domestic shipments', 'international' => 'International shipments'];

    protected $guarded = [];

    protected $casts = ['percent' => 'decimal:4', 'valid_from' => 'date', 'valid_to' => 'date'];

    public function covers(string $scope, string $country, string $day): bool
    {
        return in_array($this->applies_to, ['all', $scope], true) && ($this->country === null || $this->country === $country)
            && ($this->valid_from === null || $this->valid_from->toDateString() <= $day) && ($this->valid_to === null || $this->valid_to->toDateString() >= $day);
    }
}
