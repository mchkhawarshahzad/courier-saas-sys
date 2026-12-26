<?php

namespace App\Modules\Website;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Billing\Entitlements;
use App\Tenancy\Models\Tenant;
use App\Tenancy\Models\TenantDomain;
use App\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Custom domains: claim, prove control with a TXT record, then use. */
class DomainManager
{
    public function __construct(private readonly TenantContext $context, private readonly Entitlements $entitlements, private readonly DnsLookup $dns, private readonly AuditLogger $audit) {}

    /** Lower case, without scheme, path or final dot, in the form DNS uses. Null when it is not a usable host name. */
    public static function normalise(string $input): ?string
    {
        $host = rtrim((string) preg_replace('#^https?://|[/?\#:].*$#i', '', trim($input)), '.');
        $host = $host === '' ? false : idn_to_ascii(mb_strtolower($host), IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        $central = config('platform.central_domain');

        return $host !== false && strlen($host) <= 180 && preg_match('/^(?=.*[a-z])([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+([a-z]{2,63}|xn--[a-z0-9-]{2,59})\z/', $host)
            && $host !== $central && ! str_ends_with($host, '.'.$central) && ! str_ends_with($host, '.localhost') ? $host : null;
    }

    public function claim(string $input): TenantDomain
    {
        $host = self::normalise($input) ?? throw new DomainRuleViolation(__('Enter a domain you own, such as www.example.com.'));

        return DB::transaction(function () use ($host) {
            $tenant = $this->tenant();
            $this->entitlements->reserveDomain($tenant);

            if ($tenant->domains()->where('host', $host)->exists()) {
                throw new DomainRuleViolation(__('This domain is already in your list.'));
            }

            $domain = $tenant->domains()->create(['host' => $host, 'type' => 'custom', 'is_primary' => false, 'token' => 'courier-verify='.Str::lower(Str::random(40))]);
            $this->audit->record('domain.added', "Added the domain {$host}", $domain);

            return $domain;
        });
    }

    /** Looks at DNS now. The proof is asked for first; pointing here only decides whether the site opens. */
    public function check(TenantDomain $domain): bool
    {
        $proved = $this->holdsToken($domain);
        $points = $this->pointsHere($domain->host);

        return DB::transaction(function () use ($domain, $proved, $points) {
            $domain->fill(['checked_at' => now(), 'points_here' => $points]);

            if ($proved && $domain->verified_at === null) {
                $this->releaseOthers($domain);
                $domain->verified_at = now();
                $this->audit->record('domain.verified', "Verified the domain {$domain->host}", $domain);
            }

            try {
                $domain->save();
            } catch (UniqueConstraintViolationException) {
                throw new DomainRuleViolation(__('This domain is in use by another company.'));
            }

            return $domain->verified_at !== null;
        });
    }

    public function makePrimary(TenantDomain $domain): void
    {
        if ($domain->verified_at === null || ($domain->type === 'custom' && ! $domain->points_here)) {
            throw new DomainRuleViolation(__('The domain must be verified and point here before it can be the main address.'));
        }

        DB::transaction(function () use ($domain) {
            $this->lock();
            TenantDomain::query()->where('tenant_id', $domain->tenant_id)->update(['is_primary' => false]);
            $domain->update(['is_primary' => true]);
            $this->audit->record('domain.primary', "Made {$domain->host} the main address", $domain);
        });
    }

    public function remove(TenantDomain $domain): void
    {
        if ($domain->type !== 'custom') {
            throw new DomainRuleViolation(__('This address belongs to your account and stays.'));
        }

        DB::transaction(function () use ($domain) {
            $this->lock();
            $this->drop($domain);
            $this->audit->record('domain.removed', "Removed the domain {$domain->host}", $domain);
        });
    }

    /** @return list<string> the addresses of this platform */
    public function serverAddresses(): array
    {
        return config('platform.server_ips') ?: $this->dns->addresses(config('platform.central_domain'));
    }

    /**
     * A domain can change owner. Whoever proves control now gets it, provided the
     * record of the company that has it is gone from DNS.
     */
    private function releaseOthers(TenantDomain $domain): void
    {
        $other = TenantDomain::query()->where('verified_host', $domain->host)->whereKeyNot($domain->id)->lockForUpdate()->first();

        if ($other === null) {
            return;
        }

        if ($this->holdsToken($other)) {
            throw new DomainRuleViolation(__('This domain is in use by another company.'));
        }

        $other->update(['verified_at' => null, 'points_here' => null]);

        if ($other->is_primary) {
            $this->fallBack($other);
        }

        $this->context->run($other->tenant, fn () => $this->audit->record('domain.lost', "Lost the domain {$other->host}: its DNS record is gone and someone else proved control", $other));
    }

    private function drop(TenantDomain $domain): void
    {
        if ($domain->is_primary) {
            $this->fallBack($domain);
        }

        $domain->delete();
    }

    private function fallBack(TenantDomain $domain): void
    {
        $domain->update(['is_primary' => false]);
        TenantDomain::query()->where('tenant_id', $domain->tenant_id)->where('type', 'subdomain')->update(['is_primary' => true]);
    }

    private function holdsToken(TenantDomain $domain): bool
    {
        return $domain->token !== null && in_array($domain->token, $this->dns->txt('_courier.'.$domain->host), true);
    }

    private function pointsHere(string $host): bool
    {
        return array_intersect($this->dns->addresses($host), $this->serverAddresses()) !== [];
    }

    private function tenant(): Tenant
    {
        return $this->context->tenantOrFail();
    }

    private function lock(): void
    {
        Tenant::query()->whereKey($this->context->idOrFail())->lockForUpdate()->first();
    }
}
