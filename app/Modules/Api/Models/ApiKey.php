<?php

namespace App\Modules\Api\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Lets a merchant's own program use the API.
 *
 * @property list<string> $scopes
 * @property Carbon $created_at
 * @property Carbon|null $last_used_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $revoked_at
 */
class ApiKey extends Model
{
    use BelongsToTenant, HasPublicId;

    public const SCOPES = [
        'shipments.read' => 'See shipments, labels and proof of delivery', 'shipments.write' => 'Book and cancel shipments', 'orders.write' => 'Send orders of a shop', 'requests.write' => 'Ask for pickups',
        'rates.read' => 'Prices, services and branches', 'finance.read' => 'Collected cash, settlements and invoices', 'webhooks.manage' => 'Set up webhooks',
    ];

    protected $guarded = [];

    protected $hidden = ['key_hash'];

    protected $casts = ['scopes' => 'array', 'last_used_at' => 'datetime', 'expires_at' => 'datetime', 'revoked_at' => 'datetime'];

    /** @return BelongsTo<Merchant, $this> */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    /** @return BelongsTo<User, $this> the account that stands behind the key */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @param  Builder<self>  $query */
    public function scopeUsable(Builder $query): void
    {
        $query->whereNull('revoked_at')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
