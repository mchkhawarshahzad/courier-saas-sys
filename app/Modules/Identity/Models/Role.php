<?php

namespace App\Modules\Identity\Models;

use App\Modules\Identity\PermissionCatalogue;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Role extends Model
{
    use BelongsToTenant, HasUlids;

    public const OWNER = 'owner';

    protected $guarded = [];

    protected $casts = ['is_system' => 'boolean'];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    /** @return BelongsToMany<Permission, $this> */
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'role_permissions');
    }

    /** @return BelongsToMany<User, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'role_user');
    }

    public function isOwner(): bool
    {
        return $this->key === self::OWNER;
    }

    /** @return list<string> */
    public function permissionKeys(): array
    {
        return $this->isOwner() ? PermissionCatalogue::keys() : $this->permissions->pluck('key')->all();
    }

    /** @param  list<string>  $keys */
    public function setPermissions(array $keys): void
    {
        $ids = Permission::query()->whereIn('key', $keys)->pluck('id');
        $this->permissions()->sync($ids->mapWithKeys(fn ($id) => [$id => ['tenant_id' => $this->tenant_id]])->all());
        $this->unsetRelation('permissions');
    }
}
