<?php

namespace App\Modules\Pricing\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Merchants\Models\Merchant;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A price list in one currency: the default of the company, or the contract of a merchant. */
class RateCard extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    protected $casts = ['is_active' => 'boolean'];

    protected $hidden = ['owner'];

    /** @return BelongsTo<Merchant, $this> */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    /** @return HasMany<RateCardVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(RateCardVersion::class)->orderByDesc('version');
    }

    public function current(): ?RateCardVersion
    {
        return $this->versions->first(fn (RateCardVersion $v) => $v->state() === 'current');
    }

    public function draft(): ?RateCardVersion
    {
        return $this->versions->firstWhere('status', 'draft');
    }
}
