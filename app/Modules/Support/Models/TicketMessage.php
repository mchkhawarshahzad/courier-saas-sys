<?php

namespace App\Modules\Support\Models;

use App\Core\Support\HasPublicId;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TicketMessage extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    protected $casts = ['is_staff' => 'boolean', 'is_internal' => 'boolean'];

    /** @return HasMany<TicketFile, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(TicketFile::class)->orderBy('id');
    }
}
