<?php

namespace Tests\Feature;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Settings\PlatformSettings;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Notifications\CompanyStatusChanged;
use App\Modules\Platform\Notifications\OwnerWelcome;
use App\Modules\Platform\Notifications\SignupReceived;
use App\Modules\Platform\TenantLifecycle;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\StatusMachine;
use App\Tenancy\Enums\TenantStatus;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class SignupAndLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        Notification::fake();
    }

    private function form(array $changes = []): array
    {
        return [...['company_name' => 'Swift Parcels', 'slug' => 'swift', 'country' => 'KE', 'owner_name' => 'Amara Obi', 'email' => 'Amara@Swift.example', 'phone' => '+254 700 000000', 'plan' => $this->plan('Starter')->ulid, 'interval' => 'monthly'], ...$changes];
    }

    public function test_from_sign_up_to_a_working_panel(): void
    {
        $admin = $this->admin();
        $this->get('http://courier.test/')->assertOk()->assertSee('Starter')->assertSee('49.00');
        $this->get('http://courier.test/signup')->assertOk();
        $this->post('http://courier.test/signup', $this->form())->assertRedirect('http://courier.test/signup/done');
        $this->get('http://courier.test/signup/done')->assertOk()->assertSee('amara@swift.example');

        $tenant = Tenant::query()->where('slug', 'swift')->firstOrFail();
        $owner = $this->owner($tenant);
        $this->assertSame(TenantStatus::Pending, $tenant->status);
        $this->assertSame(['KES', 'Africa/Nairobi'], [$tenant->currency, $tenant->timezone]);
        Notification::assertSentTo([$owner, $admin], SignupReceived::class);
        $this->get($this->url($tenant, '/app/login'))->assertForbidden()->assertSee('Waiting for approval');

        $this->signInAdmin($admin);
        $this->call_('get', $this->adminUrl("/companies/{$tenant->ulid}"))->assertOk()->assertSee('Approve company');
        $this->call_('post', $this->adminUrl("/companies/{$tenant->ulid}/status"), ['action' => 'approve', 'plan' => $this->plan('Starter')->ulid, 'interval' => 'monthly', 'currency' => 'USD', 'amount' => '49', 'trial' => '1'])->assertSessionHas('status');

        $link = null;
        Notification::assertSentTo($owner, OwnerWelcome::class, function (OwnerWelcome $mail) use ($owner, $tenant, &$link) {
            $link = $this->in($tenant, fn () => $mail->toMail($owner)->actionUrl);

            return true;
        });
        $this->assertStringStartsWith('http://swift.courier.test/app/set-password/', $link);

        $this->flushSession();
        $this->call_('get', $link)->assertOk()->assertSee('amara@swift.example');
        $this->call_('post', $link, ['password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
        $this->call_('post', $link, ['password' => 'new-password-9', 'password_confirmation' => 'new-password-9'])->assertRedirect($this->url($tenant));
        $this->call_('get', $this->url($tenant))->assertRedirect($this->url($tenant, '/app/setup'));

        $steps = [
            'profile' => ['name' => 'Swift Parcels', 'email' => 'hello@swift.example', 'phone' => '+254 700 000000', 'address' => '1 Moi Avenue', 'city' => 'Nairobi', 'country' => 'KE'],
            'regional' => ['currency' => 'KES', 'timezone' => 'Africa/Nairobi', 'locale' => 'en'], 'branding' => ['skip' => '1'], 'team' => [], 'data' => [], 'sample' => [],
        ];
        $this->call_('post', $this->url($tenant, '/app/setup/profile'), ['skip' => '1'])->assertSessionHasErrors('name');
        foreach ($steps as $step => $data) {
            $this->call_('get', $this->url($tenant, "/app/setup/{$step}"))->assertOk();
            $this->call_('post', $this->url($tenant, "/app/setup/{$step}"), $data)->assertSessionHasNoErrors()->assertRedirect();
        }
        $this->assertNotNull($tenant->refresh()->onboarded_at);
        $this->call_('post', $this->url($tenant, '/app/setup/sample'))->assertRedirect();
        $this->in($tenant, function () {
            $s = Shipment::query()->sole();
            $this->assertSame(['SAMPLE', '0.0000', 'MAIN', 'Swift Parcels'], [$s->order_ref, $s->total_amount, $s->origin->code, $s->receiver_name]);
            app(StatusMachine::class)->move($s, 'cancelled', User::query()->where('type', 'staff')->firstOrFail(), ['operation_id' => (string) Str::uuid(), 'remarks' => 'Seen enough']);
        });
        $this->assertSame('Nairobi', $tenant->city);
        $this->call_('get', $this->url($tenant))->assertOk()->assertDontSee('Finish setting up');

        // The link was for one use.
        $this->flushSession();
        $this->call_('post', $link, ['password' => 'other-password-9', 'password_confirmation' => 'other-password-9']);
        $this->assertGuest('web');
    }

    public function test_bad_sign_ups_are_refused(): void
    {
        $this->tenant('taken');

        foreach ([['slug' => 'taken'], ['slug' => 'admin'], ['slug' => 'www'], ['slug' => 'Ab'], ['slug' => 'a--b'], ['slug' => '-ab'], ['slug' => 'xn--80ak'], ['country' => 'ZZ'], ['email' => 'nope'], ['plan' => 'x'], ['interval' => 'weekly'], ['website' => 'http://spam.example']] as $bad) {
            $this->post('http://courier.test/signup', $this->form($bad))->assertSessionHasErrors(array_key_first($bad));
            $this->travel(1)->hours();
        }
        $this->assertSame(1, Tenant::query()->count());
        $this->getJson('http://courier.test/signup/address?slug=taken')->assertJson(['available' => false]);
        $this->getJson('http://courier.test/signup/address?slug=free-one')->assertJson(['available' => true]);
    }

    public function test_a_hidden_or_disabled_plan_cannot_be_chosen(): void
    {
        $this->plan('Starter')->update(['is_public' => false]);
        $this->post('http://courier.test/signup', $this->form())->assertSessionHasErrors('plan');
    }

    public function test_sign_ups_can_be_closed_or_approved_automatically(): void
    {
        app(PlatformSettings::class)->update(['auto_approve_signups' => true]);
        $this->post('http://courier.test/signup', $this->form())->assertRedirect();
        $tenant = Tenant::query()->where('slug', 'swift')->firstOrFail();
        $this->assertSame(TenantStatus::Active, $tenant->status);
        Notification::assertSentTo($this->owner($tenant), OwnerWelcome::class);

        // Enterprise has no trial, so nobody gets paid access without review.
        $this->post('http://courier.test/signup', $this->form(['slug' => 'big', 'plan' => $this->plan('Enterprise')->ulid]))->assertRedirect();
        $this->assertSame(TenantStatus::Pending, Tenant::query()->where('slug', 'big')->firstOrFail()->status);

        app(PlatformSettings::class)->update(['signups_open' => false]);
        $this->post('http://courier.test/signup', $this->form(['slug' => 'late']))->assertForbidden();
    }

    public function test_suspension_locks_staff_out_on_the_next_request_and_can_be_undone(): void
    {
        $tenant = $this->tenant();
        $lifecycle = app(TenantLifecycle::class);
        $this->signIn($tenant, $this->owner($tenant));
        $this->call_('get', $this->url($tenant))->assertOk();

        $this->context()->runAsPlatform(fn () => $lifecycle->suspend($tenant, 'Unpaid'));
        $this->call_('get', $this->url($tenant))->assertForbidden()->assertSee('Account suspended');
        Notification::assertSentTo($this->owner($tenant), CompanyStatusChanged::class);

        $this->context()->runAsPlatform(fn () => $lifecycle->reactivate($tenant));
        $this->call_('get', $this->url($tenant))->assertOk();
    }

    public function test_termination_needs_confirmation_and_is_final(): void
    {
        $tenant = $this->tenant();
        $this->signInAdmin($this->admin());
        $status = $this->adminUrl("/companies/{$tenant->ulid}/status");
        $this->call_('post', $status, ['action' => 'suspend', 'reason' => 'Closing'])->assertSessionHas('status');
        $this->call_('post', $status, ['action' => 'terminate', 'reason' => 'Closing', 'confirm' => 'wrong'])->assertSessionHasErrors('confirm');
        $this->call_('post', $status, ['action' => 'terminate', 'reason' => 'Closing', 'confirm' => 'alpha'])->assertSessionHas('status');
        $this->assertSame('cancelled', $this->in($tenant, fn () => $tenant->subscription()->first()->status->value));
        $this->get($this->url($tenant, '/app/login'))->assertStatus(410);

        $this->expectException(DomainRuleViolation::class);
        $this->context()->runAsPlatform(fn () => app(TenantLifecycle::class)->reactivate($tenant));
    }

    public function test_a_company_cannot_be_approved_twice(): void
    {
        $tenant = $this->tenant();
        $this->signInAdmin($this->admin());
        $this->call_('post', $this->adminUrl("/companies/{$tenant->ulid}/status"), ['action' => 'approve', 'plan' => $this->plan()->ulid, 'interval' => 'monthly', 'currency' => 'USD', 'amount' => '1'])->assertSessionHas('error');
        $this->assertSame('149.0000', $this->in($tenant, fn () => $tenant->subscription()->first()->amount));
    }

    public function test_an_admin_can_add_a_company_directly(): void
    {
        $this->signInAdmin($this->admin());
        $this->call_('post', $this->adminUrl('/companies'), ['company_name' => 'Direct', 'slug' => 'direct', 'country' => 'AE', 'owner_name' => 'Noor', 'email' => 'noor@direct.example', 'plan' => $this->plan('Enterprise')->ulid, 'interval' => 'annual', 'currency' => 'AED', 'amount' => '40000.50', 'trial' => '1'])->assertSessionHasNoErrors()->assertRedirect();
        $tenant = Tenant::query()->where('slug', 'direct')->firstOrFail();
        $subscription = $this->in($tenant, fn () => $tenant->subscription()->first());
        $this->assertSame(['active', 'AED', '40000.5000'], [$subscription->status->value, $subscription->currency, $subscription->amount]);
        $this->assertSame(1, $this->in($tenant, fn () => User::query()->count()));
    }
}
