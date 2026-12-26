<?php

namespace Tests\Feature;

use App\Core\Settings\PlatformSettings;
use App\Modules\Identity\AccountTokens;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Notifications\TwoFactorChanged;
use App\Modules\Identity\TwoFactor;
use App\Modules\Platform\Models\PlatformAdmin;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\Operations;
use Tests\TestCase;

class TwoFactorTest extends TestCase
{
    use Operations, RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->tenant = $this->tenant('alpha');
    }

    /** @return list<string> the recovery codes */
    private function switchOn(User $user): array
    {
        return $this->in($this->tenant, function () use ($user) {
            $secret = app(TwoFactor::class)->begin($user);

            return app(TwoFactor::class)->confirm($user, TwoFactor::codeAt($secret, TwoFactor::step())) ?? $this->fail('The code was refused.');
        });
    }

    private function fresh(User $user): User
    {
        return $this->in($this->tenant, fn () => User::query()->findOrFail($user->id));
    }

    private function code(User $user, int $later = 0): string
    {
        return TwoFactor::codeAt((string) $this->fresh($user)->two_factor_secret, TwoFactor::step() + $later);
    }

    private function password(User $user, string $area = '/app')
    {
        $this->flushSession();

        return $this->call_('post', $this->url($this->tenant, "{$area}/login"), ['email' => $user->email, 'password' => self::PASSWORD]);
    }

    private function answer(string $code, string $area = '/app')
    {
        return $this->call_('post', $this->url($this->tenant, "{$area}/two-factor"), ['code' => $code]);
    }

    private function assertOutside(): void
    {
        $this->call_('get', $this->url($this->tenant, '/app/profile'))->assertRedirect($this->url($this->tenant, '/app/login'));
    }

    public function test_the_codes_match_the_samples_of_the_standard(): void
    {
        // RFC 6238, appendix B, SHA-1, the last six of eight digits.
        foreach ([59 => '287082', 1111111109 => '081804', 1234567890 => '005924', 2000000000 => '279037', 20000000000 => '353130'] as $time => $code) {
            $this->assertSame($code, TwoFactor::codeAt('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', intdiv($time, 30)));
        }
    }

    public function test_a_person_sets_it_up_and_needs_both_from_then_on(): void
    {
        Notification::fake();
        $owner = $this->owner($this->tenant);
        $this->signIn($this->tenant, $owner);
        $page = $this->url($this->tenant, '/app/profile/two-factor');
        $this->call_('post', $page, ['current_password' => 'wrong'])->assertSessionHasErrors('current_password');
        $this->call_('post', $page, ['current_password' => self::PASSWORD])->assertRedirect($page);
        $this->call_('get', $page)->assertOk()->assertSee('<svg class="qr"', false);
        $this->assertNull($this->fresh($owner)->two_factor_at);
        $this->call_('post', "{$page}/confirm", ['code' => '000000'])->assertSessionHasErrors('code');
        $this->call_('post', "{$page}/confirm", ['code' => $this->code($owner)])->assertSessionHasNoErrors();
        $codes = session('recovery_codes');
        $this->assertCount(8, $codes);
        $this->call_('get', $page)->assertOk()->assertSee($codes[0]);
        $this->call_('get', $page)->assertOk()->assertDontSee($codes[0]);
        Notification::assertSentTo($owner, TwoFactorChanged::class);
        $raw = DB::table('users')->find($owner->id);
        $this->assertStringNotContainsString($this->fresh($owner)->two_factor_secret, $raw->two_factor_secret);
        $this->assertStringNotContainsString($codes[0], $raw->two_factor_codes);

        $this->password($owner)->assertRedirect($this->url($this->tenant, '/app/two-factor'));
        $this->assertOutside();
        $this->call_('get', $this->url($this->tenant, '/app/two-factor'))->assertOk();
        $this->answer($this->code($owner))->assertSessionHasErrors('code'); // used while setting it up
        $this->travel(30)->seconds();
        $this->answer($code = $this->code($owner))->assertRedirect($this->url($this->tenant, '/app/profile')); // where they wanted to go
        $this->call_('get', $this->url($this->tenant, '/app/profile'))->assertOk();

        $this->password($owner);
        $this->answer($code)->assertSessionHasErrors('code');
        $this->assertOutside();
    }

    public function test_a_reset_link_does_not_get_past_it(): void
    {
        $owner = $this->owner($this->tenant);
        $this->switchOn($owner);
        $token = $this->in($this->tenant, fn () => app(AccountTokens::class)->issue($owner, AccountTokens::RESET));
        $new = 'another-pass-word-9';
        $this->call_('post', $this->url($this->tenant, "/app/set-password/{$token}"), ['password' => $new, 'password_confirmation' => $new])->assertRedirect($this->url($this->tenant, '/app/two-factor'));
        $this->assertOutside();
        $this->travel(1)->minutes();
        $this->answer($this->code($owner))->assertRedirect($this->url($this->tenant, '/app/profile'));
    }

    public function test_a_recovery_code_opens_once(): void
    {
        $owner = $this->owner($this->tenant);
        [$first] = $this->switchOn($owner);
        $this->password($owner);
        $this->answer(strtoupper($first))->assertRedirect($this->url($this->tenant));
        $this->assertCount(7, $this->fresh($owner)->two_factor_codes);
        $this->password($owner);
        $this->answer($first)->assertSessionHasErrors('code');
    }

    public function test_guessing_stops_after_five_tries_even_with_the_right_code(): void
    {
        $owner = $this->owner($this->tenant);
        $this->switchOn($owner);
        $this->travel(1)->minutes();

        foreach (range(1, 5) as $i) {
            $this->password($owner);
            $this->answer('000000')->assertSessionHasErrors('code');
        }

        $this->answer($this->code($owner))->assertSessionHasErrors('code');
        $this->assertOutside();
        $this->travel(16)->minutes();
        $this->password($owner);
        $this->answer($this->code($owner))->assertRedirect($this->url($this->tenant));
    }

    public function test_the_second_step_belongs_to_one_area_and_one_company_and_ends_after_ten_minutes(): void
    {
        $owner = $this->owner($this->tenant);
        $this->switchOn($owner);
        $this->password($owner);
        $this->travel(1)->minutes();
        $this->answer($this->code($owner), '/merchant')->assertRedirect();
        $this->call_('post', $this->url($this->tenant('beta'), '/app/two-factor'), ['code' => $this->code($owner)])->assertRedirect($this->url(Tenant::query()->where('slug', 'beta')->first(), '/app/login'));
        $this->travel(10)->minutes();
        $this->answer($this->code($owner))->assertRedirect($this->url($this->tenant, '/app/login'));
        $this->assertOutside();
    }

    public function test_customers_use_it_too_and_riders_do_not(): void
    {
        $customer = $this->customer($this->tenant);
        $this->switchOn($customer);
        $this->password($customer, '/account')->assertRedirect($this->url($this->tenant, '/account/two-factor'));
        $this->travel(1)->minutes();
        $this->answer($this->code($customer), '/account')->assertRedirect($this->url($this->tenant, '/account'));
        $this->call_('get', $this->url($this->tenant, '/account/profile/two-factor'))->assertOk();
        $this->assertFalse(TwoFactor::isFor(new User(['type' => 'rider'])));
    }

    public function test_a_company_can_require_it_and_then_nobody_gets_around_or_out_of_it(): void
    {
        $this->context()->runAsPlatform(fn () => $this->tenant->update(['require_two_factor' => true]));
        $owner = $this->owner($this->tenant);
        $this->signIn($this->tenant, $owner);
        $this->call_('get', $this->url($this->tenant, '/app/shipments'))->assertRedirect($this->url($this->tenant, '/app/profile/two-factor'));
        $this->switchOn($owner);
        $this->call_('get', $this->url($this->tenant, '/app/shipments'))->assertOk();
        $this->call_('post', $this->url($this->tenant, '/app/profile/two-factor/off'), ['current_password' => self::PASSWORD]);
        $this->assertNotNull($this->fresh($owner)->two_factor_at);
    }

    public function test_somebody_who_may_can_reset_it_and_nobody_else(): void
    {
        $owner = $this->owner($this->tenant);
        $cashier = $this->staff($this->tenant, 'cashier');
        $this->switchOn($owner);
        $this->switchOn($cashier);
        $url = fn (User $u) => $this->url($this->tenant, "/app/staff/{$u->ulid}/two-factor");
        $admin = $this->staff($this->tenant, 'administrator', 'Second Admin');
        $this->signIn($this->tenant, $admin);
        $this->call_('delete', $url($owner));
        $this->assertNotNull($this->fresh($owner)->two_factor_at);
        $this->call_('delete', $url($cashier))->assertSessionHas('status');
        $this->assertNull($this->fresh($cashier)->two_factor_at);
        $this->assertNull($this->fresh($cashier)->two_factor_secret);

        $this->artisan('two-factor:reset', ['email' => $owner->email, '--company' => 'alpha'])->assertSuccessful();
        $this->assertNull($this->fresh($owner)->two_factor_at);
        $this->artisan('two-factor:reset', ['email' => $owner->email, '--company' => 'alpha'])->assertFailed();
    }

    public function test_platform_admins_use_it_and_can_be_made_to(): void
    {
        $admin = $this->admin();
        $this->signInAdmin($admin);
        $this->context()->runAsPlatform(fn () => app(PlatformSettings::class)->update(['admins_two_factor' => true]));
        $this->call_('get', $this->adminUrl('/companies'))->assertRedirect($this->adminUrl('/profile/two-factor'));
        $this->call_('post', $this->adminUrl('/profile/two-factor'), ['current_password' => self::PASSWORD]);
        $secret = PlatformAdmin::query()->findOrFail($admin->id)->two_factor_secret;
        $this->call_('post', $this->adminUrl('/profile/two-factor/confirm'), ['code' => TwoFactor::codeAt($secret, TwoFactor::step())])->assertSessionHasNoErrors();
        $this->call_('get', $this->adminUrl('/companies'))->assertOk();
        $this->travel(1)->minutes();
        $this->flushSession();
        $this->call_('post', $this->adminUrl('/login'), ['email' => $admin->email, 'password' => self::PASSWORD])->assertRedirect($this->adminUrl('/two-factor'));
        $this->call_('post', $this->adminUrl('/two-factor'), ['code' => TwoFactor::codeAt($secret, TwoFactor::step())])->assertRedirect(rtrim($this->adminUrl(), '/'));
    }
}
