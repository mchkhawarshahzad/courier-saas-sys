<?php

namespace Tests\Feature;

use App\Core\Audit\AuditLog;
use App\Core\Health\HealthController;
use App\Core\Health\QueueHeartbeat;
use App\Core\Settings\PlatformSettings;
use App\Modules\Billing\FeatureCatalogue;
use App\Modules\Billing\Models\Plan;
use App\Modules\Platform\Models\Announcement;
use App\Modules\Platform\Notifications\OwnerWelcome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class PlatformPanelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
    }

    private function planForm(array $changes = []): array
    {
        $catalogue = collect(FeatureCatalogue::all());

        return array_replace([
            'name' => 'Regional', 'description' => 'For regional couriers', 'trial_days' => 10, 'grace_days' => 5, 'sort_order' => 9, 'is_public' => 1, 'is_active' => 1,
            'prices' => [['currency' => 'USD', 'billing_interval' => 'monthly', 'amount' => '75.5'], ['currency' => 'PKR', 'billing_interval' => 'monthly', 'amount' => '21000']],
            'features' => $catalogue->map(fn ($f) => $f['type'] === 'switch' ? 1 : 25)->except('staff_users')->all(),
            'unlimited' => ['staff_users' => 1],
        ], $changes);
    }

    public function test_plans_are_created_edited_and_deleted_without_code(): void
    {
        $this->signInAdmin($this->admin());
        $this->call_('get', $this->adminUrl('/plans/create'))->assertOk();
        $this->call_('post', $this->adminUrl('/plans'), $this->planForm())->assertSessionHasNoErrors()->assertRedirect($this->adminUrl('/plans'));
        $plan = Plan::query()->with(['prices', 'features'])->where('name', 'Regional')->firstOrFail();
        $this->assertSame(['21000.0000', '75.5000'], $plan->prices->pluck('amount')->sortDesc(SORT_NUMERIC)->values()->all());
        $this->assertNull($plan->features->firstWhere('feature_key', 'staff_users')->value);
        $this->get('http://courier.test/')->assertSee('Regional')->assertSee('75.50');

        $edit = $this->adminUrl("/plans/{$plan->ulid}");
        $this->call_('get', "{$edit}/edit")->assertOk()->assertSee('75.5');
        $this->call_('put', $edit, $this->planForm(['is_public' => 0, 'prices' => [['currency' => 'USD', 'billing_interval' => 'annual', 'amount' => '800']]]))->assertSessionHasNoErrors();
        $this->assertSame(['annual'], $plan->prices()->get()->map(fn ($p) => $p->billing_interval->value)->all());
        $this->get('http://courier.test/')->assertDontSee('800.00');
        $this->call_('delete', $edit)->assertSessionHas('status');
        $this->assertModelMissing($plan);
    }

    public function test_plan_mistakes_are_refused(): void
    {
        $this->signInAdmin($this->admin());
        $usd = ['currency' => 'USD', 'billing_interval' => 'monthly', 'amount' => '1'];

        foreach ([
            'name' => ['name' => 'Starter'], 'prices' => ['prices' => [$usd, $usd]], 'prices.0.amount' => ['prices' => [[...$usd, 'amount' => '-5']]],
            'prices.0.currency' => ['prices' => [[...$usd, 'currency' => 'XXX']]], 'features.staff_users' => ['unlimited' => []], 'trial_days' => ['trial_days' => 999],
        ] as $field => $change) {
            $this->call_('post', $this->adminUrl('/plans'), $this->planForm($change))->assertSessionHasErrors($field);
        }
        $this->assertSame(5, Plan::query()->count());
    }

    public function test_a_used_plan_cannot_be_deleted(): void
    {
        $this->tenant('alpha', 'Starter');
        $this->signInAdmin($this->admin());
        $this->call_('delete', $this->adminUrl("/plans/{$this->plan('Starter')->ulid}"))->assertSessionHas('error');
        $this->assertModelExists($this->plan('Starter'));
    }

    public function test_settings_show_up_where_they_are_used(): void
    {
        $this->signInAdmin($this->admin());
        $this->call_('put', $this->adminUrl('/settings'), ['platform_name' => 'Parcel Cloud', 'support_email' => 'help@parcel.example', 'default_grace_days' => 3, 'signups_open' => 1])->assertSessionHas('status');
        $this->app->forgetScopedInstances();
        $this->get('http://courier.test/')->assertSee('Parcel Cloud');
        $tenant = $this->tenant();
        $mail = $this->in($tenant, fn () => (new OwnerWelcome('token'))->toMail($this->owner($tenant)));
        $this->assertSame('Parcel Cloud', $mail->from[1]);
        $this->assertSame('help@parcel.example', $mail->replyTo[0][0]);
        $this->assertSame('Parcel Cloud', app(PlatformSettings::class)->get('platform_name'));
        $this->assertTrue($this->context()->runAsPlatform(fn () => AuditLog::query()->where('action', 'settings.platform_updated')->exists()));
    }

    public function test_announcements_reach_companies_while_live_and_can_be_dismissed(): void
    {
        $tenant = $this->tenant();
        $colleague = $this->staff($tenant, 'cashier');
        $this->signInAdmin($this->admin());
        $form = ['title' => 'Maintenance on Sunday', 'body' => 'Two hours.', 'level' => 'warn', 'starts_at' => now()->addHour()->format('Y-m-d\TH:i'), 'ends_at' => now()->addDay()->format('Y-m-d\TH:i')];
        $this->call_('post', $this->adminUrl('/announcements'), [...$form, 'ends_at' => now()->subDay()->format('Y-m-d\TH:i')])->assertSessionHasErrors('ends_at');
        $this->call_('post', $this->adminUrl('/announcements'), $form)->assertSessionHas('status');
        $announcement = Announcement::query()->firstOrFail();

        $this->signIn($tenant, $this->owner($tenant));
        $this->call_('get', $this->url($tenant))->assertDontSee('Maintenance on Sunday');
        $this->travel(2)->hours();
        $this->call_('get', $this->url($tenant))->assertSee('Maintenance on Sunday');
        $this->call_('post', $this->url($tenant, "/app/announcements/{$announcement->ulid}/dismiss"))->assertRedirect();
        $this->call_('get', $this->url($tenant))->assertDontSee('Maintenance on Sunday');
        $this->signIn($tenant, $colleague);
        $this->call_('get', $this->url($tenant))->assertSee('Maintenance on Sunday');
        $this->travel(2)->days();
        $this->call_('get', $this->url($tenant))->assertDontSee('Maintenance on Sunday');
    }

    public function test_dashboard_numbers_come_from_records(): void
    {
        $this->signInAdmin($this->admin());
        $this->call_('get', $this->adminUrl())->assertOk()->assertDontSee('USD ');
        $this->tenant('one', 'Starter');
        $this->tenant('two', 'Professional');
        $this->tenant('three', 'Business', trial: true);
        $this->pendingTenant('four');
        $page = $this->call_('get', $this->adminUrl())->assertOk()->assertSee('USD 198.00')->assertSee('Four Couriers');
        $this->assertSame(['active' => 3, 'pending' => 1], $page->viewData('counts')->map(fn ($n) => (int) $n)->sortKeys()->all());
        $this->assertSame(1, $page->viewData('trials'));
        $this->assertSame(4, array_sum(array_column($page->viewData('signups'), 'value')));
    }

    public function test_every_list_and_filter_opens(): void
    {
        $tenant = $this->tenant();
        $this->signInAdmin($this->admin());

        foreach (['/', '/companies', '/companies?q=alpha&status=active', '/companies/new', "/companies/{$tenant->ulid}", '/plans', '/announcements', '/announcements/create', '/support-access', '/admins', '/audit', '/audit?area=tenant&q=alpha&from=2026-01-01', '/settings', '/profile'] as $path) {
            $this->call_('get', $this->adminUrl($path))->assertOk();
        }
        $this->call_('get', $this->adminUrl('/search?q=alph'))->assertOk()->assertJsonFragment(['label' => 'Alpha Couriers']);
        $this->call_('get', $this->adminUrl('/search?q=%25%25'))->assertOk()->assertExactJson([]);
    }

    public function test_health_fails_until_the_scheduler_and_a_worker_report(): void
    {
        $this->get('http://alpha.unknown/up')->assertOk();
        $this->getJson('http://courier.test/health')->assertStatus(503)->assertJsonPath('checks.database', 'ok')->assertJsonPath('checks.scheduler', 'failed')->assertJsonPath('checks.queue', 'failed');
        Cache::put(HealthController::SCHEDULER_KEY, now()->timestamp);
        (new QueueHeartbeat)->handle();
        $this->getJson('http://courier.test/health')->assertOk()->assertJsonPath('status', 'ok');
        $this->travel(11)->minutes();
        $this->getJson('http://courier.test/health')->assertStatus(503);
    }

    public function test_responses_carry_security_headers(): void
    {
        $this->get('http://courier.test/')->assertHeader('X-Frame-Options', 'DENY')->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy');
    }

    public function test_company_names_are_escaped(): void
    {
        $tenant = $this->tenant();
        $tenant->update(['name' => '<script>alert(1)</script>']);
        $this->signInAdmin($this->admin());
        $this->call_('get', $this->adminUrl('/companies'))->assertOk()->assertDontSee('<script>alert(1)', false);
        $this->signIn($tenant, $this->owner($tenant));
        $this->call_('get', $this->url($tenant))->assertOk()->assertDontSee('<script>alert(1)', false);
    }

    public function test_forwarded_headers_count_only_from_a_trusted_proxy(): void
    {
        $headers = ['X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => '203.0.113.9'];
        $this->get('http://courier.test/', $headers)->assertHeaderMissing('Strict-Transport-Security');
        config(['trustedproxy.proxies' => ['127.0.0.1']]);
        $this->get('http://courier.test/', $headers)->assertHeader('Strict-Transport-Security');
        $this->assertSame('203.0.113.9', request()->ip());
    }
}
