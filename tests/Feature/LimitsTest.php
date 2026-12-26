<?php

namespace Tests\Feature;

use App\Modules\Billing\Entitlements;
use App\Modules\Billing\Models\TenantFeatureOverride;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LimitsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
    }

    private function invite($tenant, string $email)
    {
        $role = $this->in($tenant, fn () => Role::query()->where('key', 'cashier')->value('ulid'));

        return $this->call_('post', $this->url($tenant, '/app/staff'), ['name' => 'New Person', 'email' => $email, 'roles' => [$role]]);
    }

    public function test_the_staff_limit_applies_to_invites_and_reactivation(): void
    {
        $tenant = $this->tenant('alpha', 'Free trial'); // 3 accounts, owner included
        $this->signIn($tenant, $this->owner($tenant));
        $this->invite($tenant, 'one@a.example')->assertSessionHas('status');
        $this->invite($tenant, 'two@a.example')->assertSessionHas('status');
        $this->invite($tenant, 'three@a.example')->assertSessionHas('error');

        $two = $this->in($tenant, fn () => User::query()->where('email', 'two@a.example')->firstOrFail());
        $this->call_('put', $this->url($tenant, "/app/staff/{$two->ulid}/active"), ['active' => 0])->assertSessionHas('status');
        $this->invite($tenant, 'three@a.example')->assertSessionHas('status');
        $this->call_('put', $this->url($tenant, "/app/staff/{$two->ulid}/active"), ['active' => 1])->assertSessionHas('error');
        $this->assertSame(3, $this->in($tenant, fn () => app(Entitlements::class)->usage($tenant, 'staff_users')));
    }

    public function test_plan_edits_and_overrides_take_effect(): void
    {
        $tenant = $this->tenant('alpha', 'Starter');
        $entitlements = app(Entitlements::class);
        $value = fn () => $this->in($tenant, fn () => $entitlements->value($tenant, 'staff_users'));
        $this->assertSame(10, $value());
        $this->plan('Starter')->features()->where('feature_key', 'staff_users')->update(['value' => 12]);
        $this->assertSame(12, $value());

        $this->signInAdmin($this->admin());
        $url = $this->adminUrl("/companies/{$tenant->ulid}/limits");
        $this->call_('post', $url, ['feature' => 'staff_users', 'mode' => 'value', 'value' => 40])->assertSessionHasErrors('reason');
        $this->call_('post', $url, ['feature' => 'staff_users', 'mode' => 'value', 'value' => 40, 'reason' => 'Peak season', 'expires_at' => now()->addDays(5)->format('Y-m-d')])->assertSessionHas('status');
        $this->assertSame(40, $value());
        $this->travel(6)->days();
        $this->assertSame(12, $value());
        $this->call_('post', $url, ['feature' => 'staff_users', 'mode' => 'unlimited', 'reason' => 'Contract'])->assertSessionHas('status');
        $this->assertNull($value());
        $this->call_('post', $url, ['feature' => 'staff_users', 'mode' => 'plan'])->assertSessionHas('status');
        $this->assertSame(12, $value());
        $this->assertSame(0, $this->in($tenant, fn () => TenantFeatureOverride::query()->count()));
    }

    public function test_storage_is_limited_and_replaced_logos_free_their_space(): void
    {
        Storage::fake('local');
        $tenant = $this->tenant('alpha', 'Starter');
        $this->context()->runAsPlatform(fn () => TenantFeatureOverride::create(['tenant_id' => $tenant->id, 'feature_key' => 'storage_mb', 'value' => 1, 'reason' => 'test']));
        $this->signIn($tenant, $this->owner($tenant));
        $url = $this->url($tenant, '/app/settings/branding');
        $this->call_('put', $url, ['logo' => UploadedFile::fake()->image('a.png', 10, 10)->size(700)])->assertSessionHas('status');
        $first = Storage::disk('local')->allFiles();
        $this->assertCount(1, $first);
        $this->call_('put', $url, ['logo' => UploadedFile::fake()->image('b.png', 10, 10)->size(900)])->assertSessionHas('error');
        $this->assertSame($first, Storage::disk('local')->allFiles(), 'A refused upload must leave nothing behind.');
        $this->call_('put', $url, ['logo' => UploadedFile::fake()->image('c.png', 10, 10)->size(200)])->assertSessionHas('status');
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->call_('put', $url, ['logo' => UploadedFile::fake()->create('x.svg', 1, 'image/svg+xml')])->assertSessionHasErrors('logo');
        $this->call_('put', $url, ['logo' => UploadedFile::fake()->createWithContent('x.png', '<?php echo 1;')])->assertSessionHasErrors('logo');
        $this->call_('put', $url, ['remove_logo' => 1])->assertSessionHas('status');
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_brand_colours_need_white_label(): void
    {
        $basic = $this->tenant('basic', 'Starter');
        $this->signIn($basic, $this->owner($basic));
        $this->call_('put', $this->url($basic, '/app/settings/branding'), ['brand_color' => '#aa0000']);
        $this->assertNull($basic->refresh()->brand_color);
        $this->call_('get', $this->url($basic))->assertSee('Powered by');

        $pro = $this->tenant('pro', 'Professional');
        $this->signIn($pro, $this->owner($pro));
        $this->call_('put', $this->url($pro, '/app/settings/branding'), ['brand_color' => '#aa0000'])->assertSessionHas('status');
        $this->call_('put', $this->url($pro, '/app/settings/branding'), ['brand_color' => 'red;}'])->assertSessionHasErrors('brand_color');
        $this->call_('get', $this->url($pro))->assertSee('--brand:#aa0000', false)->assertDontSee('Powered by');
    }
}
