<?php

namespace App\Modules\Website\Models;

use App\Core\Support\HasPublicId;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Something the company lists on its website, in one language or in all of them.
 *
 * @property int $tenant_id
 * @property bool $is_active
 */
abstract class SiteEntry extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    protected $casts = ['is_active' => 'boolean'];

    /** @param  Builder<static>  $query */
    public function scopeShown(Builder $query, string $locale): void
    {
        $query->where('is_active', true)->where(fn ($q) => $q->whereNull('locale')->orWhere('locale', $locale))->orderBy('position')->orderBy('id');
    }

    /** @return array{string, string} label and tone */
    public function state(): array
    {
        return $this->is_active ? ['Showing', 'good'] : ['Off', 'mute'];
    }
}
