<?php

namespace App\Modules\Identity;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;

class RoleManager
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @param  list<string>  $permissions */
    public function create(User $actor, string $name, ?string $description, array $permissions, string $audience = 'staff'): Role
    {
        $this->assertMayGrant($actor, $permissions, $audience);

        return DB::transaction(function () use ($name, $description, $permissions, $audience) {
            $role = Role::create(['name' => $name, 'description' => $description, 'audience' => $audience, 'is_system' => false]);
            $role->setPermissions($permissions);
            $this->audit->record('role.created', "Created the role {$name}", $role, [], ['permissions' => $permissions]);

            return $role;
        });
    }

    /** @param  list<string>  $permissions */
    public function update(User $actor, Role $role, string $name, ?string $description, array $permissions): Role
    {
        if (! $this->mayEdit($actor, $role)) {
            throw new DomainRuleViolation(__('You cannot edit this role.'));
        }

        $this->assertMayGrant($actor, $permissions, $role->audience);

        return DB::transaction(function () use ($role, $name, $description, $permissions) {
            $before = $role->permissionKeys();
            $role->update(['name' => $name, 'description' => $description]);
            $role->setPermissions($permissions);
            sort($before);
            sort($permissions);

            if ($role->wasChanged() || $before !== $permissions) {
                $this->audit->record('role.updated', "Updated the role {$name}", $role, ['permissions' => $before], ['permissions' => $permissions]);
            }

            return $role;
        });
    }

    public function delete(User $actor, Role $role): void
    {
        if ($role->is_system) {
            throw new DomainRuleViolation(__('Default roles cannot be deleted.'));
        }

        if (! $this->mayEdit($actor, $role)) {
            throw new DomainRuleViolation(__('You cannot edit this role.'));
        }

        DB::transaction(function () use ($role) {
            Role::query()->whereKey($role->id)->lockForUpdate()->first();

            if ($role->users()->exists()) {
                throw new DomainRuleViolation(__('People still have this role. Give them another role first.'));
            }

            $this->audit->record('role.deleted', "Deleted the role {$role->name}", $role, ['permissions' => $role->permissionKeys()]);
            $role->delete();
        });
    }

    /** The owner and merchant administrator are fixed, and nobody edits a staff role above their own rights. */
    public function mayEdit(User $actor, Role $role): bool
    {
        return ! $role->isFixed() && ($role->audience === 'merchant' || $actor->hasAllPermissions($role->permissionKeys()));
    }

    /**
     * Permissions of the merchant portal reach no company data, so anyone who manages roles can hand them out.
     *
     * @param  list<string>  $permissions
     */
    private function assertMayGrant(User $actor, array $permissions, string $audience): void
    {
        if (array_diff($permissions, $audience === 'merchant' ? PermissionCatalogue::portalKeys() : PermissionCatalogue::keys()) !== []) {
            throw new DomainRuleViolation(__('These permissions do not belong to this kind of role.'));
        }

        if ($audience === 'staff' && ! $actor->hasAllPermissions($permissions)) {
            throw new DomainRuleViolation(__('You can only grant permissions that you hold yourself.'));
        }
    }
}
