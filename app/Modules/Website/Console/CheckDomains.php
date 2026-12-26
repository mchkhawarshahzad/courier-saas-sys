<?php

namespace App\Modules\Website\Console;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Website\DomainManager;
use App\Tenancy\Models\TenantDomain;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

class CheckDomains extends Command
{
    protected $signature = 'domains:check {--list : Print verified custom domains that point here, for the certificate script}';

    protected $description = 'Look up the DNS of every custom domain again';

    public function handle(DomainManager $domains, TenantContext $context): int
    {
        if ($this->option('list')) {
            TenantDomain::query()->where('type', 'custom')->whereNotNull('verified_at')->where('points_here', true)->orderBy('id')->pluck('host')->each(fn ($host) => $this->line($host));

            return self::SUCCESS;
        }

        foreach (TenantDomain::query()->with('tenant')->where('type', 'custom')->where('created_at', '>', now()->subDays(30))->orWhereNotNull('verified_at')->where('type', 'custom')->lazyById(100) as $domain) {
            try {
                $context->run($domain->tenant, fn () => $domains->check($domain));
            } catch (DomainRuleViolation $e) {
                $this->components->warn("{$domain->host}: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
