<?php

namespace App\Tenancy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Read before a tenant is known, so it is deliberately not tenant-scoped. */
class TenantDomain extends Model
{
    protected $guarded = [];

    protected $casts = [
        'is_primary' => 'boolean',
        'verified_at' => 'datetime',
        'checked_at' => 'datetime',
        'points_here' => 'boolean',
    ];

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
