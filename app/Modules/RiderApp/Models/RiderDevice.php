<?php

namespace App\Modules\RiderApp\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Identity\Models\User;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One installation of the app that a rider signed in to.
 *
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $signed_out_at
 */
class RiderDevice extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    protected $hidden = ['token_hash', 'push_token'];

    protected $casts = ['last_seen_at' => 'datetime', 'signed_out_at' => 'datetime'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @param Builder<self> $query */
    public function scopeSignedIn(Builder $query): void
    {
        $query->whereNull('signed_out_at');
    }
}
