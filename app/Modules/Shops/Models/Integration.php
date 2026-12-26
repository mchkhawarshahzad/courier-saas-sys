<?php

namespace App\Modules\Shops\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Shops\ShopAdapter;
use App\Modules\Shops\ShopCatalogue;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A shop of a merchant.
 *
 * @property array<string, mixed> $credentials
 * @property array<string, mixed> $settings book (auto or manual), service, address, weight, statuses, cod, delivered, returned
 * @property Carbon|null $imported_until
 * @property Carbon|null $failing_since
 */
class Integration extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    protected $hidden = ['credentials'];

    protected $attributes = ['is_active' => true];

    protected $casts = ['credentials' => 'encrypted:array', 'settings' => 'array', 'is_active' => 'boolean', 'imported_until' => 'datetime', 'failing_since' => 'datetime', 'removed_at' => 'datetime'];

    /** @return BelongsTo<Merchant, $this> */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<IntegrationOrder, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(IntegrationOrder::class);
    }

    public function adapter(): ShopAdapter
    {
        return ShopCatalogue::adapter($this->provider);
    }

    public function setting(string $key): string
    {
        return (string) ($this->settings[$key] ?? $this->adapter()::DEFAULTS[$key] ?? '');
    }

    /** Where the shop calls us. */
    public function hookUrl(): string
    {
        return $this->tenant->url("/hooks/shops/{$this->ulid}");
    }

    /** @param  array{0: ?int, 1: ?int}  $answer  status and milliseconds */
    public function log(string $direction, string $action, bool $ok, ?string $detail = null, array $answer = [null, null]): void
    {
        IntegrationLog::create(['integration_id' => $this->id, 'direction' => $direction, 'action' => mb_substr($action, 0, 160), 'is_ok' => $ok, 'detail' => $detail === null ? null : mb_substr($detail, 0, 500), 'status' => $answer[0], 'duration_ms' => $answer[1]]);
    }
}
