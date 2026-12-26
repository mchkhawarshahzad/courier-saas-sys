<?php

namespace Tests\Feature;

use App\Modules\Identity\Models\Permission;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\PermissionCatalogue;
use App\Modules\Identity\PermissionSync;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PermissionsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->tenant = $this->tenant();
    }

    private function role(string $key): Role
    {
        return $this->in($this->tenant, fn () => Role::query()->where('key', $key)->firstOrFail());
    }

    public function test_each_default_role_reaches_exactly_the_pages_it_is_allowed(): void
    {
        $this->assertSame(19, $this->in($this->tenant, fn () => Role::query()->where('is_system', true)->count()));
        $pages = [
            '/app' => null, '/app/profile' => null, '/app/subscription' => null,
            '/app/settings' => 'settings.view', '/app/setup/profile' => 'settings.update',
            '/app/staff' => 'users.view', '/app/staff/new' => 'users.create',
            '/app/roles' => 'roles.view', '/app/roles/new' => 'roles.manage',
            '/app/audit' => 'audit.view', '/app/support-access' => 'support_access.view',
        ];

        foreach (PermissionCatalogue::defaultRoles() as $key => $role) {
            if ($role['audience'] !== 'staff') {
                continue;
            }

            $this->signIn($this->tenant, $this->staff($this->tenant, $key, $key));

            foreach ($pages as $path => $permission) {
                $allowed = $permission === null || $role['permissions'] === ['*'] || in_array($permission, $role['permissions'], true);
                $this->assertSame($allowed ? 200 : 403, $this->call_('get', $this->url($this->tenant, $path))->getStatusCode(), "{$key} on {$path}");
            }
        }
    }

    /** A new route in the panel must either check a permission or be listed here. */
    public function test_every_panel_route_checks_a_permission(): void
    {
        $open = ['dashboard', 'logout', 'search', 'announcements.dismiss', 'profile', 'profile.update', 'profile.password', 'subscription', 'portal.dashboard', 'live.auth']; // the live channel checks for itself
        // Everyone may do these; a customer account shows nothing but the person's own records, and a rider's area only their own runs.
        $own = '/^(two-factor(\..+)?|(portal|account)\.(logout|two-factor(\..+)?|profile(\..+)?|messages\..+)|account\..+|rider\..+)$/';

        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with((string) $route->getName(), 'tenant.') || ! in_array('auth:web', $route->gatherMiddleware(), true)) {
                continue;
            }

            $checks = collect($route->gatherMiddleware())->filter(fn ($m) => is_string($m) && str_starts_with($m, 'can:'));
            $name = substr($route->getName(), 7);
            in_array($name, $open, true) || preg_match($own, $name)
                ? $this->assertCount(0, $checks)
                : $this->assertTrue($checks->isNotEmpty() && $checks->every(fn ($m) => PermissionCatalogue::has(substr($m, 4))), $route->getName());
        }
    }

    public function test_changes_are_refused_without_the_permission(): void
    {
        $auditor = $this->staff($this->tenant, 'auditor');
        $target = $this->staff($this->tenant, 'cashier');
        $cashier = $this->role('cashier');
        $this->signIn($this->tenant, $auditor);

        foreach ([
            ['post', '/app/staff'], ['put', "/app/staff/{$target->ulid}"], ['put', "/app/staff/{$target->ulid}/active"], ['post', "/app/staff/{$target->ulid}/invite"],
            ['post', '/app/roles'], ['put', "/app/roles/{$cashier->ulid}"], ['delete', "/app/roles/{$cashier->ulid}"],
            ['put', '/app/settings/profile'], ['post', '/app/setup/profile'],
        ] as [$method, $path]) {
            $this->call_($method, $this->url($this->tenant, $path))->assertForbidden();
        }
    }

    public function test_nobody_can_give_themselves_or_others_more_than_they_hold(): void
    {
        $admin = $this->staff($this->tenant, 'administrator', 'Admin');
        $owner = $this->owner($this->tenant);
        $ownerRole = $this->role('owner');
        $cashierRole = $this->role('cashier');
        $this->signIn($this->tenant, $admin);
        $details = ['name' => 'Admin', 'email' => $admin->email];

        // Making themselves or a new person an owner.
        $this->call_('put', $this->url($this->tenant, "/app/staff/{$admin->ulid}"), [...$details, 'roles' => [$ownerRole->ulid]])->assertSessionHas('error');
        $this->call_('post', $this->url($this->tenant, '/app/staff'), ['name' => 'X', 'email' => 'x@x.example', 'roles' => [$ownerRole->ulid]])->assertSessionHas('error');
        // Taking over the owner's account by changing its email.
        $this->call_('put', $this->url($this->tenant, "/app/staff/{$owner->ulid}"), ['name' => 'Me', 'email' => 'me@x.example', 'roles' => [$cashierRole->ulid]])->assertSessionHas('error');
        $this->call_('put', $this->url($this->tenant, "/app/staff/{$owner->ulid}/active"), ['active' => 0])->assertSessionHas('error');
        // Granting a permission the administrator role does not have.
        $this->call_('post', $this->url($this->tenant, '/app/roles'), ['name' => 'Sneaky', 'permissions' => ['support_access.manage']])->assertSessionHas('error');
        $this->call_('put', $this->url($this->tenant, "/app/roles/{$cashierRole->ulid}"), ['name' => 'Cashier', 'permissions' => ['support_access.manage']])->assertSessionHas('error');
        $this->call_('put', $this->url($this->tenant, "/app/roles/{$ownerRole->ulid}"), ['name' => 'Owner', 'permissions' => []])->assertSessionHas('error');

        $this->assertSame('owner@alpha.example', $this->owner($this->tenant)->email);
        $this->assertFalse($this->in($this->tenant, fn () => User::query()->findOrFail($admin->id)->isOwner()));
        $this->assertFalse($this->in($this->tenant, fn () => Role::query()->where('name', 'Sneaky')->exists()));
    }

    public function test_the_last_owner_stays(): void
    {
        $owner = $this->owner($this->tenant);
        $invited = $this->in($this->tenant, function () {
            $user = User::create(['name' => 'Not joined', 'email' => 'nj@a.example']);
            $user->setRoles([Role::query()->where('key', 'owner')->first()]);

            return $user;
        });
        $this->signIn($this->tenant, $owner);
        $demote = fn () => $this->call_('put', $this->url($this->tenant, "/app/staff/{$owner->ulid}"), ['name' => $owner->name, 'email' => $owner->email, 'roles' => [$this->role('cashier')->ulid]]);

        $demote()->assertSessionHas('error'); // The other owner has never joined, so does not count.
        $this->call_('put', $this->url($this->tenant, "/app/staff/{$owner->ulid}/active"), ['active' => 0])->assertSessionHas('error');
        $this->in($this->tenant, fn () => $invited->forceFill(['password' => self::PASSWORD])->save());
        $demote()->assertSessionHas('status');
        $this->call_('get', $this->url($this->tenant, '/app/staff'))->assertForbidden();
    }

    public function test_custom_roles_from_creation_to_deletion(): void
    {
        $this->signIn($this->tenant, $this->owner($this->tenant));
        $url = $this->url($this->tenant, '/app/roles');
        $this->call_('post', $url, ['name' => 'Team lead', 'permissions' => ['users.view']])->assertSessionHas('status');
        $this->call_('post', $url, ['name' => 'Team lead', 'permissions' => []])->assertSessionHasErrors('name');
        $this->call_('post', $url, ['name' => 'Bad', 'permissions' => ['everything']])->assertSessionHasErrors('permissions.0');
        $role = $this->in($this->tenant, fn () => Role::query()->where('name', 'Team lead')->firstOrFail());
        $lead = $this->staff($this->tenant, 'cashier', 'Lead');
        $this->in($this->tenant, fn () => $lead->setRoles([$role]));

        $this->call_('get', "{$url}/{$role->ulid}")->assertOk();
        $this->call_('delete', "{$url}/{$role->ulid}")->assertSessionHas('error');
        $this->call_('put', "{$url}/{$role->ulid}", ['name' => 'Team lead', 'permissions' => ['audit.view']])->assertSessionHas('status');
        $this->signIn($this->tenant, $lead);
        $this->call_('get', $this->url($this->tenant, '/app/staff'))->assertForbidden();
        $this->call_('get', $this->url($this->tenant, '/app/audit'))->assertOk()->assertSee('Updated the role Team lead');

        $this->in($this->tenant, fn () => $lead->setRoles([$this->in($this->tenant, fn () => Role::query()->where('key', 'cashier')->first())]));
        $this->signIn($this->tenant, $this->owner($this->tenant));
        $this->call_('delete', "{$url}/{$role->ulid}")->assertSessionHas('status');
        $this->call_('delete', "{$url}/{$this->role('cashier')->ulid}")->assertSessionHas('error');
    }

    public function test_a_new_permission_reaches_default_roles_and_leaves_company_choices_alone(): void
    {
        $auditor = $this->role('auditor');
        $keys = fn (string $role) => $this->in($this->tenant, fn () => Role::query()->with('permissions')->where('key', $role)->first()->permissionKeys());
        // This company took "View staff" away from auditors.
        DB::table('role_permissions')->where('role_id', $auditor->id)->where('permission_id', Permission::query()->where('key', 'users.view')->value('id'))->delete();
        // And "View roles" and an obsolete permission did, and did not, exist in the last release.
        Permission::query()->where('key', 'roles.view')->delete();
        Permission::query()->create(['key' => 'old.gone', 'module' => 'Old', 'label' => 'Old', 'description' => '', 'sort_order' => 99]);

        $this->assertSame(['added' => ['roles.view'], 'removed' => ['old.gone']], app(PermissionSync::class)->sync());
        $this->assertContains('roles.view', $keys('auditor'));
        $this->assertNotContains('users.view', $keys('auditor'));
        $this->assertNotContains('roles.view', $keys('cashier'));
        $this->assertSame(['added' => [], 'removed' => []], app(PermissionSync::class)->sync());
    }
}
