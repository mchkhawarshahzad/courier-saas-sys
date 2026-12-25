<?php

namespace Tests;

use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Models\Plan;
use App\Modules\Company\SetupProgress;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\PermissionSync;
use App\Modules\Onboarding\TenantProvisioner;
use App\Modules\Platform\Models\PlatformAdmin;
use App\Modules\Platform\TenantLifecycle;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Closure;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Notification;

abstract class TestCase extends BaseTestCase
{
    public const PASSWORD = 'correct-horse-7';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    protected function context(): TenantContext
    {
        return app(TenantContext::class);
    }

    /** Permissions and starter plans, without the demo companies. */
    protected function platformReady(): void
    {
        app(PermissionSync::class)->sync();
        $this->seed(PlanSeeder::class);
    }

    protected function plan(string $name = 'Professional'): Plan
    {
        return Plan::query()->with(['prices', 'features'])->where('name', $name)->firstOrFail();
    }

    protected function pendingTenant(string $slug): Tenant
    {
        return app(TenantProvisioner::class)->create([
            'company_name' => ucfirst($slug).' Couriers', 'slug' => $slug, 'country' => 'PK',
            'owner_name' => ucfirst($slug).' Owner', 'email' => "owner@{$slug}.example",
        ]);
    }

    /** An approved company whose owner has a password and has finished setup. */
    protected function tenant(string $slug = 'alpha', string $plan = 'Professional', bool $trial = false): Tenant
    {
        Notification::fake();
        $plan = $this->plan($plan);
        $tenant = $this->pendingTenant($slug);

        return $this->context()->runAsPlatform(function () use ($tenant, $plan, $trial) {
            $tenant = app(TenantLifecycle::class)->approve($tenant, $plan, BillingInterval::Monthly, $plan->priceFor('USD', BillingInterval::Monthly), $trial);
            User::query()->where('tenant_id', $tenant->id)->firstOrFail()->forceFill(['password' => self::PASSWORD])->save();

            foreach (array_keys(SetupProgress::steps()) as $step) {
                SetupProgress::complete($tenant, $step);
            }

            return $tenant->refresh();
        });
    }

    protected function owner(Tenant $tenant): User
    {
        return $this->in($tenant, fn () => User::query()->where('type', 'staff')->oldest('id')->firstOrFail());
    }

    protected function staff(Tenant $tenant, string $roleKey, string $name = 'Staff Member'): User
    {
        return $this->in($tenant, function () use ($roleKey, $name) {
            $user = User::create(['name' => $name, 'email' => str($name)->slug().uniqid().'@example.com', 'password' => self::PASSWORD]);
            $user->setRoles([Role::query()->where('key', $roleKey)->firstOrFail()]);

            return $user;
        });
    }

    protected function admin(string $email = 'admin@platform.example'): PlatformAdmin
    {
        return PlatformAdmin::query()->create(['name' => 'Platform Admin', 'email' => $email, 'password' => self::PASSWORD]);
    }

    protected function in(Tenant $tenant, Closure $callback): mixed
    {
        return $this->context()->run($tenant, $callback);
    }

    protected function url(Tenant $tenant, string $path = '/app'): string
    {
        return "http://{$tenant->slug}.courier.test{$path}";
    }

    protected function adminUrl(string $path = '/'): string
    {
        return "http://admin.courier.test{$path}";
    }

    /** Signs in through the real form, so session stamping and middleware are part of every test. */
    protected function signIn(Tenant $tenant, User $user): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $area = ['staff' => '/app', 'merchant' => '/merchant', 'customer' => '/account', 'rider' => '/rider'][$user->type->value];
        $this->post($this->url($tenant, $area.'/login'), ['email' => $user->email, 'password' => self::PASSWORD])->assertRedirect();
        $this->app['auth']->forgetGuards();

        return $this;
    }

    protected function signInAdmin(PlatformAdmin $admin): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->post($this->adminUrl('/login'), ['email' => $admin->email, 'password' => self::PASSWORD])->assertRedirect();
        $this->app['auth']->forgetGuards();

        return $this;
    }

    /** A request as a fresh PHP process would handle it: the signed-in account is read from the session again. */
    protected function call_(string $method, string $url, array $data = [])
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetScopedInstances();

        // A route keeps its controller, and with it services of the request before.
        foreach ($this->app['router']->getRoutes() as $route) {
            $route->flushController();
        }

        return $this->{$method}($url, $data);
    }
}
