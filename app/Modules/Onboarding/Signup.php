<?php

namespace App\Modules\Onboarding;

use App\Core\Settings\PlatformSettings;
use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Models\Plan;
use App\Modules\Billing\Models\PlanPrice;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\PlatformAdmin;
use App\Modules\Platform\Notifications\SignupReceived;
use App\Modules\Platform\TenantLifecycle;
use App\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\DB;

/** Public registration of a courier company. */
class Signup
{
    public function __construct(
        private readonly TenantProvisioner $provisioner,
        private readonly TenantLifecycle $lifecycle,
        private readonly PlatformSettings $settings,
    ) {}

    /** @param array{company_name: string, slug: string, country: string, owner_name: string, email: string, phone?: ?string} $data */
    public function register(array $data, Plan $plan, BillingInterval $interval): Tenant
    {
        return DB::transaction(function () use ($data, $plan, $interval) {
            $tenant = $this->provisioner->create($data, $plan, $interval);
            $price = self::suggestedPrice($tenant, $plan, $interval);

            if ($this->settings->get('auto_approve_signups') && $price && $plan->trial_days > 0) {
                return $this->lifecycle->approve($tenant, $plan, $price->billing_interval, $price->money(), trial: true);
            }

            User::query()->where('tenant_id', $tenant->id)->get()->each(fn (User $owner) => $owner->notify(new SignupReceived($tenant)));
            PlatformAdmin::query()->where('is_active', true)->get()->each(fn (PlatformAdmin $admin) => $admin->notify(new SignupReceived($tenant)));

            return $tenant;
        });
    }

    /** The price in the company's own currency if the plan has one, else the plan's first for that interval. */
    public static function suggestedPrice(Tenant $tenant, Plan $plan, BillingInterval $interval): ?PlanPrice
    {
        $prices = $plan->prices->where('billing_interval', $interval);

        return $prices->firstWhere('currency', $tenant->currency) ?? $prices->first() ?? $plan->prices->first();
    }
}
