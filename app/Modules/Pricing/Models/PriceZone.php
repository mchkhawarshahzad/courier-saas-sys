<?php

namespace App\Modules\Pricing\Models;

use App\Core\Support\HasPublicId;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A group of places that share prices. */
class PriceZone extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    /** @return HasMany<PriceZonePlace, $this> */
    public function places(): HasMany
    {
        return $this->hasMany(PriceZonePlace::class)->orderBy('country')->orderBy('city');
    }

    public function covers(string $country, string $city, string $postal): bool
    {
        return $this->places->contains(fn (PriceZonePlace $p) => $p->country === $country
            && ($p->city === null || mb_strtolower($p->city) === mb_strtolower(trim($city)))
            && ($p->postal_prefix === null || ($postal !== '' && str_starts_with(self::code($postal), self::code($p->postal_prefix)))));
    }

    private static function code(string $postal): string
    {
        return strtoupper(str_replace([' ', '-'], '', $postal));
    }
}
