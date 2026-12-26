<?php

namespace App\Modules\Platform\Models;

use App\Modules\Identity\Models\User;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $expires_at
 * @property Carbon $created_at
 */
class SupportAccessGrant extends Model
{
    use BelongsToTenant, HasUlids;

    public const LEVELS = ['read_only' => 'Read only', 'full' => 'Full access'];

    protected $guarded = [];

    protected $hidden = ['entry_token_hash'];

    protected $casts = [
        'decided_at' => 'datetime',
        'expires_at' => 'datetime',
        'entry_token_expires_at' => 'datetime',
        'last_used_at' => 'datetime',
    ];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    /** @return BelongsTo<PlatformAdmin, $this> */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(PlatformAdmin::class, 'platform_admin_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isUsable(): bool
    {
        return $this->status === 'approved' && $this->expires_at?->isFuture() && $this->admin->is_active;
    }

    /** The stored status, corrected for time that has passed since the scheduler last ran. */
    public function currentStatus(): string
    {
        return $this->status === 'approved' && $this->expires_at?->isPast() ? 'expired' : $this->status;
    }

    public function levelLabel(): string
    {
        return self::LEVELS[$this->access_level];
    }

    public function tone(): string
    {
        return ['requested' => 'warn', 'approved' => 'good', 'denied' => 'bad'][$this->currentStatus()] ?? 'mute';
    }
}
