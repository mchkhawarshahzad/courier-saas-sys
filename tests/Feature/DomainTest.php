<?php

namespace Tests\Feature;

use App\Modules\Website\DnsLookup;
use App\Modules\Website\DomainManager;
use App\Tenancy\Models\Tenant;
use App\Tenancy\Models\TenantDomain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DomainTest extends TestCase
{
    use RefreshDatabase;

    /** @var array{txt: array<string, list<string>>, addresses: array<string, list<string>>} */
    public static array $dns;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        self::$dns = ['txt' => [], 'addresses' => []];
        config(['platform.server_ips' => ['203.0.113.7']]);
        $this->app->bind(DnsLookup::class, fn () => new class extends DnsLookup
        {
            public function txt(string $host): array
            {
                return DomainTest::$dns['txt'][$host] ?? [];
            }

            public function addresses(string $host): array
            {
                return DomainTest::$dns['addresses'][$host] ?? [];
            }
        });
        $this->platformReady();
        $this->tenant = $this->tenant();
        $this->signIn($this->tenant, $this->owner($this->tenant));
    }

    private function send(string $method, string $path = '', array $data = [])
    {
        return $this->call_($method, $this->url($this->tenant, "/app/website/domains{$path}"), $data);
    }

    private function claim(string $host): TenantDomain
    {
        $this->send('post', '', ['host' => $host])->assertSessionHasNoErrors()->assertSessionMissing('error');

        return TenantDomain::query()->where('tenant_id', $this->tenant->id)->where('type', 'custom')->latest('id')->firstOrFail();
    }

    private function prove(TenantDomain $domain, bool $points = true): void
    {
        self::$dns['txt']["_courier.{$domain->host}"] = [$domain->token];
        self::$dns['addresses'][$domain->host] = $points ? ['203.0.113.7'] : ['198.51.100.1'];
    }

    public function test_names_are_normalised_and_checked(): void
    {
        foreach (['https://WWW.Alpha.example/path?x' => 'www.alpha.example', 'alpha.example.' => 'alpha.example', 'münchen.example' => 'xn--mnchen-3ya.example'] as $given => $host) {
            $this->assertSame($host, DomainManager::normalise($given));
        }

        foreach (['courier.test', 'beta.courier.test', 'localhost', '10.0.0.1', '10.0.0.1:8080', 'alpha', '-a.example', 'a b.example', '[::1]'] as $bad) {
            $this->assertNull(DomainManager::normalise($bad), $bad);
        }
    }

    public function test_a_domain_works_only_after_proof(): void
    {
        $domain = $this->claim('www.alpha.example');
        $this->get('http://www.alpha.example/')->assertNotFound();
        $this->send('post', "/{$domain->id}/check")->assertSessionHas('error');
        $this->send('put', "/{$domain->id}/primary")->assertSessionHas('error');

        $this->prove($domain, points: false);
        $this->send('post', "/{$domain->id}/check")->assertSessionHas('status', 'You own www.alpha.example. It does not point here yet.');
        $this->prove($domain);
        $this->send('post', "/{$domain->id}/check")->assertSessionHas('status', 'www.alpha.example is ready.');
        $this->get('http://www.alpha.example/')->assertOk()->assertSee('Alpha Couriers');

        $this->send('put', "/{$domain->id}/primary")->assertSessionHas('status');
        $this->get('http://www.alpha.example/about')->assertSee('rel="canonical" href="http://www.alpha.example/about"', false);
        $this->artisan('domains:check --list')->expectsOutput('www.alpha.example')->assertSuccessful();

        // Without it the company is back at its first address.
        $this->send('delete', "/{$domain->id}")->assertSessionHas('status');
        $this->get('http://www.alpha.example/')->assertNotFound();
        $this->assertSame('alpha.courier.test', TenantDomain::query()->where('tenant_id', $this->tenant->id)->where('is_primary', true)->value('host'));
    }

    public function test_the_plan_limits_domains(): void
    {
        $limit = $this->plan()->featureValue('custom_domains');

        for ($i = 1; $i <= $limit; $i++) {
            $this->claim("d{$i}.alpha.example");
        }

        $this->send('post', '', ['host' => 'more.alpha.example'])->assertSessionHas('error');
        $this->assertSame($limit, TenantDomain::query()->where('type', 'custom')->count());
    }

    public function test_only_proof_of_control_moves_a_domain_to_another_company(): void
    {
        $mine = $this->claim('shop.example');
        $this->prove($mine);
        $this->send('post', "/{$mine->id}/check");

        $other = $this->tenant('beta');
        $this->signIn($other, $this->owner($other));
        $domains = $this->url($other, '/app/website/domains');
        $this->call_('post', $domains, ['host' => 'shop.example'])->assertSessionMissing('error');
        $theirs = TenantDomain::query()->where('tenant_id', $other->id)->where('type', 'custom')->sole();
        $this->call_('post', "{$domains}/{$theirs->id}/check")->assertSessionHas('error');
        $this->call_('post', "{$domains}/{$mine->id}/check")->assertNotFound(); // not theirs to check

        // Both records present: the company that has it keeps it.
        self::$dns['txt']['_courier.shop.example'] = [$mine->token, $theirs->token];
        $this->call_('post', "{$domains}/{$theirs->id}/check")->assertSessionHas('error');
        $this->get('http://shop.example/')->assertSee('Alpha Couriers');

        self::$dns['txt']['_courier.shop.example'] = [$theirs->token];
        $this->call_('post', "{$domains}/{$theirs->id}/check")->assertSessionHas('status');
        $this->get('http://shop.example/')->assertSee('Beta Couriers');
        $this->assertNull($mine->refresh()->verified_at);
    }

    public function test_the_daily_check_notices_a_domain_that_moved_away(): void
    {
        $domain = $this->claim('www.alpha.example');
        $this->prove($domain);
        $this->artisan('domains:check')->assertSuccessful();
        $this->assertTrue($domain->refresh()->points_here);
        self::$dns['addresses']['www.alpha.example'] = ['198.51.100.1'];
        $this->artisan('domains:check')->assertSuccessful();
        $this->assertFalse($domain->refresh()->points_here);
        $this->artisan('domains:check --list')->doesntExpectOutput('www.alpha.example');
    }
}
