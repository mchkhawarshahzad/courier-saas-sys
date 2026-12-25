<?php

namespace App\Modules\Identity;

use App\Modules\Identity\Models\Permission;
use App\Modules\Identity\Models\Role;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

class PermissionSync
{
    public function __construct(private readonly TenantContext $context) {}

    /**
     * Brings the permissions table in line with the catalogue. A permission that
     * is new in this release is granted to the default roles that include it, in
     * every company. Existing grants are left as each company set them.
     *
     * @return array{added: list<string>, removed: list<string>}
     */
    public function sync(): array
    {
        return $this->context->runAsPlatform(fn () => DB::transaction(function () {
            $existing = Permission::query()->pluck('key')->all();
            $order = 0;

            foreach ([...PermissionCatalogue::modules(), ...PermissionCatalogue::portalModules(), ...PermissionCatalogue::riderModules()] as $module => $permissions) {
                foreach ($permissions as $key => $details) {
                    Permission::query()->updateOrCreate(['key' => $key], ['module' => $module, 'sort_order' => $order++, ...$details]);
                }
            }

            $all = [...PermissionCatalogue::keys(), ...PermissionCatalogue::portalKeys(), ...PermissionCatalogue::riderKeys()];
            $added = array_values(array_diff($all, $existing));
            $removed = array_values(array_diff($existing, $all));
            Permission::query()->whereIn('key', $removed)->delete();
            $this->grantToDefaultRoles($added);

            return compact('added', 'removed');
        }));
    }

    /** Creates the default roles for a new company. */
    public function createDefaultRoles(Tenant $tenant): void
    {
        foreach (PermissionCatalogue::defaultRoles() as $key => $definition) {
            $role = Role::create([
                'tenant_id' => $tenant->id,
                'key' => $key,
                'name' => $definition['name'],
                'description' => $definition['description'],
                'audience' => $definition['audience'],
                'is_system' => true,
            ]);

            if ($key !== Role::OWNER) {
                $role->setPermissions($definition['permissions']);
            }
        }
    }

    /** @param  list<string>  $added */
    private function grantToDefaultRoles(array $added): void
    {
        $ids = Permission::query()->whereIn('key', $added)->pluck('id', 'key');

        foreach (PermissionCatalogue::defaultRoles() as $roleKey => $definition) {
            foreach (array_intersect($added, $definition['permissions']) as $permission) {
                Role::query()->where('key', $roleKey)->where('is_system', true)->chunkById(500, function ($roles) use ($ids, $permission) {
                    DB::table('role_permissions')->insertOrIgnore($roles->map(fn (Role $role) => [
                        'tenant_id' => $role->tenant_id,
                        'role_id' => $role->id,
                        'permission_id' => $ids[$permission],
                    ])->all());
                });
            }
        }
    }
}
