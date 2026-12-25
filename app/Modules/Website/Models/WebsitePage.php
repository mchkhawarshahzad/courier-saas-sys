<?php

namespace App\Modules\Website\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Identity\Models\User;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WebsitePage extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    protected $casts = ['is_starter' => 'boolean'];

    /** @return HasMany<WebsiteSection, $this> */
    public function sections(): HasMany
    {
        return $this->hasMany(WebsiteSection::class)->orderBy('position');
    }

    /** @return BelongsTo<User, $this> */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function isPublished(): bool
    {
        return $this->status === 'published';
    }
}
