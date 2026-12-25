<?php

namespace Tests\Feature;

use App\Modules\Identity\AccountTokens;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Notifications\PasswordResetLink;
use App\Modules\Identity\Notifications\StaffInvitation;
use App\Modules\Platform\Models\PlatformAdmin;
use App\Modules\Platform\Notifications\AdminInvitation;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->tenant = $this->tenant();
    }

    public function test_sign_in_and_out(): void
    {
        $owner = $this->owner($this->tenant);
        $this->get($this->url($this->tenant, '/app/staff'))->assertRedirect($this->url($this->tenant, '/app/login'));
        $this->post($this->url($this->tenant, '/app/login'), ['email' => 'OWNER@alpha.example', 'password' => self::PASSWORD])->assertRedirect($this->url($this->tenant, '/app/staff'));
        $this->call_('get', $this->url($this->tenant, '/app/login'))->assertRedirect($this->url($this->tenant));
        $this->assertNotNull($this->in($this->tenant, fn () => $owner->fresh())->last_login_at);
        $this->call_('post', $this->url($this->tenant, '/app/logout'))->assertRedirect($this->url($this->tenant, '/app/login'));
        $this->call_('get', $this->url($this->tenant))->assertRedirect($this->url($this->tenant, '/app/login'));
    }

    public function test_five_wrong_passwords_pause_that_address_on_that_company_only(): void
    {
        $other = $this->tenant('beta');
        $try = fn (Tenant $tenant, string $email, string $password) => $this->post($this->url($tenant, '/app/login'), compact('email', 'password'));

        for ($i = 0; $i < 5; $i++) {
            $try($this->tenant, 'owner@alpha.example', 'wrong')->assertSessionHasErrors(['email' => 'The email or password is not correct.']);
        }
        $try($this->tenant, 'owner@alpha.example', self::PASSWORD)->assertSessionHasErrors('email');
        $this->assertStringContainsString('Too many attempts', session('errors')->first('email'));
        $this->assertGuest('web');
        $try($other, 'owner@beta.example', self::PASSWORD)->assertSessionHasNoErrors();
        $this->travel(61)->seconds();
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $try($this->tenant, 'owner@alpha.example', self::PASSWORD)->assertSessionHasNoErrors();
    }

    public function test_deactivated_and_invited_people_cannot_sign_in(): void
    {
        $user = $this->staff($this->tenant, 'cashier');
        $this->signIn($this->tenant, $user);
        $this->in($this->tenant, fn () => $user->update(['is_active' => false]));
        $this->call_('get', $this->url($this->tenant))->assertRedirect($this->url($this->tenant, '/app/login'));
        $this->post($this->url($this->tenant, '/app/login'), ['email' => $user->email, 'password' => self::PASSWORD])->assertSessionHasErrors('email');

        $this->in($this->tenant, fn () => User::create(['name' => 'Invited', 'email' => 'inv@a.example']));
        $this->post($this->url($this->tenant, '/app/login'), ['email' => 'inv@a.example', 'password' => ''])->assertSessionHasErrors('password');
        $this->post($this->url($this->tenant, '/app/login'), ['email' => 'inv@a.example', 'password' => 'x'])->assertSessionHasErrors('email');
    }

    public function test_an_invitation_from_mail_to_first_page(): void
    {
        $this->signIn($this->tenant, $this->owner($this->tenant));
        $role = $this->in($this->tenant, fn () => Role::query()->where('key', 'auditor')->first());
        $this->call_('post', $this->url($this->tenant, '/app/staff'), ['name' => 'Lena', 'email' => 'Lena@a.example', 'roles' => [$role->ulid]])->assertSessionHas('status');
        $lena = $this->in($this->tenant, fn () => User::query()->where('email', 'lena@a.example')->firstOrFail());
        $this->call_('post', $this->url($this->tenant, "/app/staff/{$lena->ulid}/invite"))->assertSessionHas('status');

        $links = Notification::sent($lena, StaffInvitation::class)->map(fn ($n) => $this->in($this->tenant, fn () => $n->toMail($lena)->actionUrl))->values();
        $this->assertCount(2, $links);
        $this->flushSession();
        $this->call_('get', $links[0])->assertSee('This link no longer works'); // Replaced by the second one.
        $this->call_('post', $links[1], ['password' => 'lena-password-1', 'password_confirmation' => 'lena-password-1'])->assertRedirect($this->url($this->tenant));
        $this->call_('get', $this->url($this->tenant, '/app/audit'))->assertOk();

        $this->signIn($this->tenant, $this->owner($this->tenant));
        $this->call_('post', $this->url($this->tenant, "/app/staff/{$lena->ulid}/invite"))->assertSessionHas('error');
    }

    public function test_password_reset(): void
    {
        $owner = $this->owner($this->tenant);
        $known = $this->post($this->url($this->tenant, '/app/forgot-password'), ['email' => $owner->email])->assertSessionHas('status');
        $message = session('status');
        $this->post($this->url($this->tenant, '/app/forgot-password'), ['email' => 'nobody@a.example'])->assertSessionHas('status', $message);
        Notification::assertSentToTimes($owner, PasswordResetLink::class, 1);
        $link = $this->in($this->tenant, fn () => Notification::sent($owner, PasswordResetLink::class)->first()->toMail($owner)->actionUrl);
        $this->assertDatabaseMissing('account_tokens', ['token_hash' => basename($link)]);

        $this->travel(61)->minutes();
        $this->get($link)->assertSee('This link no longer works');
        $this->post($link, ['password' => 'late-password-1', 'password_confirmation' => 'late-password-1'])->assertRedirect($link);
        $this->assertGuest('web');
    }

    public function test_changing_a_password_keeps_this_browser_and_ends_others(): void
    {
        $owner = $this->owner($this->tenant);
        $this->signIn($this->tenant, $owner);
        $this->call_('get', $this->url($this->tenant))->assertOk();
        $otherBrowser = session()->all();

        $url = $this->url($this->tenant, '/app/profile/password');
        $new = ['password' => 'changed-pass-1', 'password_confirmation' => 'changed-pass-1'];
        $this->call_('put', $url, ['current_password' => 'wrong', ...$new])->assertSessionHasErrors('current_password');
        $this->call_('put', $url, ['current_password' => self::PASSWORD, ...$new])->assertSessionHas('status');
        $this->call_('get', $this->url($this->tenant))->assertOk();
        $this->call_('get', $this->url($this->tenant))->assertOk();

        $this->flushSession();
        $this->withSession($otherBrowser);
        $this->call_('get', $this->url($this->tenant))->assertRedirect($this->url($this->tenant, '/app/login'));
    }

    public function test_changing_an_email_cancels_open_links(): void
    {
        $user = $this->staff($this->tenant, 'cashier');
        $token = app(AccountTokens::class)->issue($user, AccountTokens::RESET);
        $this->signIn($this->tenant, $this->owner($this->tenant));
        $role = $this->in($this->tenant, fn () => Role::query()->where('key', 'cashier')->first());
        $this->call_('put', $this->url($this->tenant, "/app/staff/{$user->ulid}"), ['name' => 'N', 'email' => 'new@a.example', 'roles' => [$role->ulid]])->assertSessionHas('status');
        $this->assertNull($this->in($this->tenant, fn () => app(AccountTokens::class)->account($token)));
    }

    public function test_platform_admins(): void
    {
        $admin = $this->admin();
        $this->get($this->adminUrl())->assertRedirect($this->adminUrl('/login'));
        $this->post($this->adminUrl('/login'), ['email' => 'owner@alpha.example', 'password' => self::PASSWORD])->assertSessionHasErrors('email');
        $this->signInAdmin($admin);
        $this->call_('post', $this->adminUrl('/admins'), ['name' => 'Second', 'email' => 'second@platform.example'])->assertSessionHas('status');
        $second = PlatformAdmin::query()->where('email', 'second@platform.example')->firstOrFail();
        $link = $this->context()->runAsPlatform(fn () => Notification::sent($second, AdminInvitation::class)->first()->toMail($second)->actionUrl);

        $this->flushSession();
        $this->call_('post', $link, ['password' => 'second-pass-1', 'password_confirmation' => 'second-pass-1'])->assertRedirect('http://admin.courier.test');
        $this->call_('get', $this->adminUrl())->assertOk();
        $this->call_('put', $this->adminUrl("/admins/{$second->ulid}"), ['action' => 'deactivate'])->assertSessionHas('error');
        $secondSession = session()->all();

        $this->signInAdmin($admin);
        $this->call_('put', $this->adminUrl("/admins/{$second->ulid}"), ['action' => 'deactivate'])->assertSessionHas('status');
        $this->flushSession();
        $this->withSession($secondSession);
        $this->call_('get', $this->adminUrl())->assertRedirect($this->adminUrl('/login'));
    }

    public function test_the_first_admin_is_made_on_the_command_line(): void
    {
        $this->artisan('platform:admin', ['--name' => 'First', '--email' => 'First@p.example'])->expectsQuestion('Password', 'short')->assertFailed();
        $this->artisan('platform:admin', ['--name' => 'First', '--email' => 'First@p.example'])->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $this->signInAdmin(PlatformAdmin::query()->where('email', 'first@p.example')->firstOrFail());
        $this->call_('get', $this->adminUrl())->assertOk();
    }

    public function test_passwords_are_stored_hashed_and_never_logged(): void
    {
        $this->signIn($this->tenant, $this->owner($this->tenant));
        $this->assertStringStartsWith('$2y$', $this->owner($this->tenant)->password);
        $logs = DB::table('audit_logs')->get()->toJson();
        $this->assertStringNotContainsString(self::PASSWORD, $logs);
        $this->assertStringNotContainsString('$2y$', $logs);
    }
}
