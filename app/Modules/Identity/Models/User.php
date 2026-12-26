<?php

namespace App\Modules\Identity\Models;

use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\PermissionCatalogue;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Platform\Models\SupportAccessGrant;
use App\Tenancy\BelongsToTenant;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * An account inside one courier company.
 *
 * @property UserType $type
 * @property Carbon|null $last_login_at
 * @property string|null $two_factor_secret
 * @property list<string>|null $two_factor_codes
 * @property Carbon|null $two_factor_at
 * @property int|null $two_factor_step
 */
class User extends Authenticatable implements HasLocalePreference
{
    use BelongsToTenant, HasUlids, Notifiable;

    protected $guarded = [];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret', 'two_factor_codes'];

    protected $attributes = ['type' => 'staff', 'is_active' => true, 'is_service' => false];

    protected $casts = [
        'type' => UserType::class,
        'password' => 'hashed',
        'is_active' => 'boolean',
        'is_service' => 'boolean',
        'email_verified_at' => 'datetime',
        'last_login_at' => 'datetime',
        'erased_at' => 'datetime',
        'two_factor_secret' => 'encrypted',
        'two_factor_codes' => 'array',
        'two_factor_at' => 'datetime',
        'two_factor_step' => 'integer',
    ];

    /** The grant behind a support session; set by EnsureStaffAccess on each request. */
    public ?SupportAccessGrant $supportGrant = null;

    /** @var array<string, bool>|null */
    private ?array $choices = null;

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    /** @return BelongsToMany<Role, $this> */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_user');
    }

    /** @return BelongsTo<Merchant, $this> */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    /** Emails arrive in the language the person used on the website. */
    public function preferredLocale(): ?string
    {
        return $this->locale;
    }

    /** @param Builder<self> $query */
    public function scopeStaff(Builder $query): void
    {
        $query->where('users.type', UserType::Staff);
    }

    /**
     * Not the accounts behind API keys.
     *
     * @param  Builder<self>  $query
     */
    public function scopePeople(Builder $query): void
    {
        $query->where('users.is_service', false);
    }

    /** @return array<string, bool> "event|channel" => what this person chose, where they chose */
    public function choices(): array
    {
        return $this->choices ??= DB::table('message_preferences')->where('tenant_id', $this->tenant_id)->where('user_id', $this->id)->get()->mapWithKeys(fn ($r) => ["{$r->event}|{$r->channel}" => (bool) $r->is_on])->all();
    }

    public function isSupport(): bool
    {
        return $this->type === UserType::Support;
    }

    public function isOwner(): bool
    {
        return $this->roles->contains(fn (Role $role) => $role->isOwner());
    }

    /** Nobody reads the mail of an API key. */
    public function routeNotificationForMail(): ?string
    {
        return $this->is_service ? null : $this->email;
    }

    public function hasPassword(): bool
    {
        return $this->password !== null;
    }

    /** @return list<string> */
    public function permissionKeys(): array
    {
        if ($this->isSupport()) {
            return match ($this->supportGrant?->access_level) {
                'read_only' => array_values(array_filter(PermissionCatalogue::keys(), PermissionCatalogue::isReadOnly(...))),
                'full' => array_values(array_diff(PermissionCatalogue::keys(), PermissionCatalogue::withheldFromSupport())),
                default => [],
            };
        }

        $this->loadMissing('roles.permissions');

        return $this->roles->flatMap(fn (Role $role) => $role->permissionKeys())->unique()->values()->all();
    }

    public function hasPermission(string $key): bool
    {
        return in_array($key, $this->permissionKeys(), true);
    }

    /** @param  list<string>  $keys */
    public function hasAllPermissions(array $keys): bool
    {
        return array_diff($keys, $this->permissionKeys()) === [];
    }

    /** @param  iterable<Role>  $roles */
    public function setRoles(iterable $roles): void
    {
        $this->roles()->sync(
            collect($roles)->mapWithKeys(fn (Role $role) => [$role->id => ['tenant_id' => $this->tenant_id]])->all()
        );
        $this->unsetRelation('roles');
    }

    public function initials(): string
    {
        $words = preg_split('/\s+/', trim($this->name)) ?: [];

        return mb_strtoupper(mb_substr($words[0] ?? '?', 0, 1).(count($words) > 1 ? mb_substr(end($words), 0, 1) : ''));
    }
}
