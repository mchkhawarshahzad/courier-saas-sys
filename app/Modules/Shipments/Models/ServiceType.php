<?php

namespace App\Modules\Shipments\Models;

use App\Core\Support\HasPublicId;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class ServiceType extends Model
{
    use BelongsToTenant, HasPublicId;

    public const SCOPES = ['domestic' => 'Domestic', 'international' => 'International', 'both' => 'Domestic and international'];

    protected $guarded = [];

    protected $attributes = ['scope' => 'domestic', 'volumetric_divisor' => 5000, 'is_active' => true, 'is_priority' => false];

    protected $casts = ['is_active' => 'boolean', 'is_priority' => 'boolean'];

    public function serves(string $scope): bool
    {
        return $this->scope === 'both' || $this->scope === $scope;
    }
}
