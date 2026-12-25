<?php

namespace App\Modules\Onboarding;

use App\Core\Audit\AuditLogger;
use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Models\Plan;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\PermissionSync;
use App\Modules\Shipments\OperationsDefaults;
use App\Modules\Website\WebsiteDefaults;
use App\Tenancy\Enums\TenantStatus;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use NumberFormatter;

/** Creates a company with its subdomain, default roles and owner. It starts as "pending". */
class TenantProvisioner
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly PermissionSync $permissions,
        private readonly OperationsDefaults $operations,
        private readonly WebsiteDefaults $website,
        private readonly AuditLogger $audit,
    ) {}

    /** @param array{company_name: string, slug: string, country: string, owner_name: string, email: string, phone?: ?string} $data */
    public function create(array $data, ?Plan $plan = null, ?BillingInterval $interval = null): Tenant
    {
        return $this->context->runAsPlatform(fn () => DB::transaction(function () use ($data, $plan, $interval) {
            $tenant = Tenant::create([
                'name' => $data['company_name'],
                'slug' => $data['slug'],
                'status' => TenantStatus::Pending,
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'country' => $data['country'],
                'currency' => $this->currencyOf($data['country']),
                'timezone' => $this->timezoneOf($data['country']),
                'requested_plan_id' => $plan?->id,
                'requested_interval' => $interval?->value,
            ]);

            $tenant->domains()->create([
                'host' => $tenant->slug.'.'.config('platform.central_domain'),
                'type' => 'subdomain',
                'is_primary' => true,
                'verified_at' => now(),
            ]);

            $this->permissions->createDefaultRoles($tenant);
            $this->operations->install($tenant);
            $this->website->install($tenant);

            $owner = User::create([
                'tenant_id' => $tenant->id,
                'name' => $data['owner_name'],
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
            ]);
            $owner->setRoles(Role::query()->where('tenant_id', $tenant->id)->where('key', Role::OWNER)->get());

            $this->audit->record('tenant.created', "Created the company {$tenant->name}", $tenant, [], ['slug' => $tenant->slug, 'owner' => $owner->email], $tenant);

            return $tenant;
        }));
    }

    private function currencyOf(string $country): string
    {
        $code = (new NumberFormatter("en_{$country}", NumberFormatter::CURRENCY))->getTextAttribute(NumberFormatter::CURRENCY_CODE);

        return in_array($code, config('platform.currencies'), true) ? $code : 'USD';
    }

    private function timezoneOf(string $country): string
    {
        return DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, $country)[0] ?? 'UTC';
    }
}
