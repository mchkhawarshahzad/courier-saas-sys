<?php

namespace App\Modules\Dispatch\Models;

use App\Core\Support\SeenByViewer;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Dispatch\Geo;
use App\Modules\Identity\Models\User;
use App\Modules\Riders\Models\Rider;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * @property list<string>|null $postal_codes
 * @property list<string>|null $cities
 * @property list<array{0: float, 1: float}>|null $polygon
 */
class Zone extends Model
{
    use BelongsToTenant, SeenByViewer;

    protected $table = 'delivery_zones';

    protected $guarded = [];

    protected $casts = ['postal_codes' => 'array', 'cities' => 'array', 'polygon' => 'array', 'is_active' => 'boolean'];

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsToMany<Rider, $this> */
    public function riders(): BelongsToMany
    {
        return $this->belongsToMany(Rider::class, 'rider_zone', 'delivery_zone_id', 'rider_id');
    }

    /** @param Builder<self> $query */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $ids = app(BranchAccess::class)->ids($user);
        $query->when($ids !== null, fn ($q) => $q->whereIn('delivery_zones.branch_id', $ids));
    }

    /** A drawn area decides when the position is known; otherwise the postal code or the city. */
    public function contains(Shipment $shipment): bool
    {
        if (count($this->polygon ?? []) > 2 && $shipment->receiver_latitude !== null) {
            return Geo::inside([(float) $shipment->receiver_latitude, (float) $shipment->receiver_longitude], $this->polygon);
        }

        $code = str_replace(' ', '', mb_strtoupper((string) $shipment->receiver_postal_code));

        foreach ($this->postal_codes ?? [] as $prefix) {
            if ($code !== '' && str_starts_with($code, str_replace(' ', '', mb_strtoupper($prefix)))) {
                return true;
            }
        }

        return in_array(mb_strtolower($shipment->receiver_city), array_map(mb_strtolower(...), $this->cities ?? []), true);
    }
}
