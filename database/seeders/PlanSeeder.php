<?php

namespace Database\Seeders;

use App\Modules\Billing\Models\Plan;
use App\Tenancy\TenantContext;
use Illuminate\Database\Seeder;

/** Starting point for a new installation. Everything here is edited in the panel afterwards. */
class PlanSeeder extends Seeder
{
    public function run(TenantContext $context): void
    {
        if (Plan::query()->exists()) {
            return;
        }

        $context->runAsPlatform(function () {
            // name, description, monthly USD, annual USD, trial days, limits in catalogue order
            $plans = [
                ['Free trial', 'Try every basic feature before you choose', '0', null, 14, ['staff_users' => 3, 'storage_mb' => 100, 'white_label' => 0, 'monthly_shipments' => 100, 'branches' => 1, 'merchants' => 5, 'custom_domains' => 0, 'riders' => 2, 'mobile_app' => 1, 'api_requests' => 1000, 'ecommerce' => 0, 'international' => 0, 'advanced_reports' => 0]],
                ['Starter', 'For a single office', '49', '490', 14, ['staff_users' => 10, 'storage_mb' => 2048, 'white_label' => 0, 'monthly_shipments' => 2000, 'branches' => 3, 'merchants' => 50, 'custom_domains' => 0, 'riders' => 15, 'mobile_app' => 1, 'api_requests' => 20000, 'ecommerce' => 0, 'international' => 0, 'advanced_reports' => 0]],
                ['Professional', 'For a growing network of branches', '149', '1490', 14, ['staff_users' => 50, 'storage_mb' => 20480, 'white_label' => 1, 'monthly_shipments' => 15000, 'branches' => 15, 'merchants' => 500, 'custom_domains' => 1, 'riders' => 100, 'mobile_app' => 1, 'api_requests' => 250000, 'ecommerce' => 1, 'international' => 0, 'advanced_reports' => 0]],
                ['Business', 'For national and cross-border operations', '399', '3990', 14, ['staff_users' => 250, 'storage_mb' => 102400, 'white_label' => 1, 'monthly_shipments' => 75000, 'branches' => 75, 'merchants' => 5000, 'custom_domains' => 3, 'riders' => 500, 'mobile_app' => 1, 'api_requests' => 2000000, 'ecommerce' => 1, 'international' => 1, 'advanced_reports' => 1]],
                ['Enterprise', 'For large networks, with agreed terms', '1200', '12000', 0, ['staff_users' => null, 'storage_mb' => null, 'white_label' => 1, 'monthly_shipments' => null, 'branches' => null, 'merchants' => null, 'custom_domains' => null, 'riders' => null, 'mobile_app' => 1, 'api_requests' => null, 'ecommerce' => 1, 'international' => 1, 'advanced_reports' => 1]],
            ];

            foreach ($plans as $order => [$name, $description, $monthly, $annual, $trial, $limits]) {
                $plan = Plan::create([
                    'name' => $name, 'slug' => str($name)->slug(), 'description' => $description,
                    'trial_days' => $trial, 'grace_days' => $monthly === '0' ? 0 : 7, 'sort_order' => $order + 1,
                ]);
                $plan->prices()->create(['currency' => 'USD', 'billing_interval' => 'monthly', 'amount' => $monthly]);

                if ($annual !== null) {
                    $plan->prices()->create(['currency' => 'USD', 'billing_interval' => 'annual', 'amount' => $annual]);
                }

                foreach ($limits as $key => $value) {
                    $plan->features()->create(['feature_key' => $key, 'value' => $value]);
                }
            }
        });
    }
}
