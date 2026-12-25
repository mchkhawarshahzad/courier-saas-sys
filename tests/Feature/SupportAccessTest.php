<?php

namespace Tests\Feature;

use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\PlatformAdmin;
use App\Modules\Platform\Models\SupportAccessGrant;
use App\Modules\Platform\Notifications\SupportAccessRequested;
use App\Modules\Platform\SupportAccess;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SupportAccessTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private PlatformAdmin $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->tenant = $this->tenant();
        $this->admin = $this->admin();
    }

    private function request(string $level = 'full'): SupportAccessGrant
    {
        $this->signInAdmin($this->admin);
        $this->call_('post', $this->adminUrl("/companies/{$this->tenant->ulid}/support-access"), ['access_level' => $level, 'minutes' => 60, 'reason' => 'Checking a reported problem'])->assertSessionHas('status');

        return $this->grant();
    }

    private function grant(): SupportAccessGrant
    {
        return $this->in($this->tenant, fn () => SupportAccessGrant::query()->latest('id')->firstOrFail());
    }

    private function decide(SupportAccessGrant $grant, string $decision)
    {
        $this->signIn($this->tenant, $this->owner($this->tenant));

        return $this->call_('post', $this->url($this->tenant, "/app/support-access/{$grant->ulid}"), compact('decision'));
    }

    /** Leaves this test's browser signed in as support. Returns the entry link. */
    private function enter(SupportAccessGrant $grant): string
    {
        $this->signInAdmin($this->admin);
        $link = $this->call_('post', $this->adminUrl("/support-access/{$grant->ulid}/enter"))->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith($this->url($this->tenant, '/support/enter/'), $link);
        $this->flushSession();
        $this->call_('get', $link)->assertRedirect($this->url($this->tenant));

        return $link;
    }

    public function test_entry_needs_the_companys_approval(): void
    {
        $grant = $this->request();
        Notification::assertSentTo($this->owner($this->tenant), SupportAccessRequested::class);
        $this->call_('post', $this->adminUrl("/support-access/{$grant->ulid}/enter"))->assertSessionHas('error');
        $this->decide($grant, 'deny')->assertSessionHas('status');
        $this->signInAdmin($this->admin);
        $this->call_('post', $this->adminUrl("/support-access/{$grant->ulid}/enter"))->assertSessionHas('error');
        $this->decide($grant, 'approve')->assertSessionHas('error');
    }

    public function test_only_the_admin_who_asked_can_enter(): void
    {
        $grant = $this->request();
        $this->decide($grant, 'approve');
        $this->signInAdmin($this->admin('other@platform.example'));
        $this->call_('post', $this->adminUrl("/support-access/{$grant->ulid}/enter"))->assertSessionHas('error');
    }

    public function test_full_access_works_but_cannot_touch_accounts_or_its_own_approval(): void
    {
        $grant = $this->request();
        $this->decide($grant, 'approve')->assertSessionHas('status');
        $link = $this->enter($grant);

        $this->call_('get', $this->url($this->tenant))->assertOk()->assertSee('platform support');
        $this->call_('put', $this->url($this->tenant, '/app/settings/regional'), ['currency' => 'USD', 'timezone' => 'UTC', 'locale' => 'en'])->assertSessionHas('status');
        $this->call_('post', $this->url($this->tenant, '/app/staff'), [])->assertForbidden();
        $this->call_('get', $this->url($this->tenant, '/app/roles/new'))->assertForbidden();
        $this->call_('post', $this->url($this->tenant, "/app/support-access/{$grant->ulid}"), ['decision' => 'approve'])->assertForbidden();

        $this->flushSession();
        $this->call_('get', $link)->assertForbidden(); // One use.

        // The stand-in account is not staff: it takes no seat, is not listed and cannot sign in or reset a password.
        $this->assertSame(1, $this->in($this->tenant, fn () => User::query()->staff()->count()));
        $this->call_('post', $this->url($this->tenant, '/app/login'), ['email' => $this->admin->email, 'password' => self::PASSWORD])->assertSessionHasErrors('email');
        $this->signIn($this->tenant, $this->owner($this->tenant));
        $this->call_('get', $this->url($this->tenant, '/app/staff'))->assertDontSee($this->admin->email);
        $this->call_('get', $this->url($this->tenant, '/app/audit'))->assertSee('entered with approved support access')->assertSee('platform support');
    }

    public function test_read_only_access_cannot_write(): void
    {
        $grant = $this->request('read_only');
        $this->decide($grant, 'approve');
        $this->enter($grant);
        $this->call_('get', $this->url($this->tenant, '/app/settings'))->assertOk();
        $this->call_('put', $this->url($this->tenant, '/app/settings/regional'), ['currency' => 'USD'])->assertForbidden();
        $this->call_('put', $this->url($this->tenant, '/app/profile'), ['name' => 'X'])->assertForbidden();
        $this->call_('post', $this->url($this->tenant, '/app/logout'))->assertRedirect();
    }

    public function test_revocation_and_expiry_take_effect_on_the_next_request(): void
    {
        $grant = $this->request();
        $this->decide($grant, 'approve');
        $this->enter($grant);
        $supportSession = session()->all();
        $this->travel(59)->minutes();
        $this->call_('get', $this->url($this->tenant))->assertOk();
        $this->travel(2)->minutes();
        $this->call_('get', $this->url($this->tenant))->assertRedirect($this->url($this->tenant, '/app/login'));

        $grant = $this->request();
        $this->decide($grant, 'approve');
        $this->enter($grant);
        $supportSession = session()->all();
        $this->decide($grant, 'revoke')->assertSessionHas('status');
        $this->flushSession();
        $this->withSession($supportSession);
        $this->call_('get', $this->url($this->tenant))->assertRedirect($this->url($this->tenant, '/app/login'));
    }

    public function test_an_entry_link_lapses_after_a_minute(): void
    {
        $grant = $this->request();
        $this->decide($grant, 'approve');
        $this->signInAdmin($this->admin);
        $link = $this->call_('post', $this->adminUrl("/support-access/{$grant->ulid}/enter"))->headers->get('Location');
        $this->travel(61)->seconds();
        $this->flushSession();
        $this->call_('get', $link)->assertForbidden();
    }

    public function test_a_deactivated_admin_loses_support_sessions(): void
    {
        $grant = $this->request();
        $this->decide($grant, 'approve');
        $this->enter($grant);
        $this->admin->update(['is_active' => false]);
        $this->call_('get', $this->url($this->tenant))->assertRedirect($this->url($this->tenant, '/app/login'));
    }

    public function test_one_open_request_at_a_time_and_old_ones_lapse(): void
    {
        $this->request();
        $this->call_('post', $this->adminUrl("/companies/{$this->tenant->ulid}/support-access"), ['access_level' => 'full', 'minutes' => 60, 'reason' => 'Asking once again'])->assertSessionHas('error');
        $this->call_('post', $this->adminUrl("/companies/{$this->tenant->ulid}/support-access"), ['access_level' => 'full', 'minutes' => 99999, 'reason' => 'Asking for too long'])->assertSessionHasErrors('minutes');
        $this->travel(8)->days();
        $this->context()->runAsPlatform(fn () => app(SupportAccess::class)->expireStale());
        $this->assertSame('expired', $this->grant()->status);
    }
}
