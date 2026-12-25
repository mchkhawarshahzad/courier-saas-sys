<?php

namespace Database\Seeders;

use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Models\Plan;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Billing\SubscriptionManager;
use App\Modules\Company\CompanySettings;
use App\Modules\Company\SetupProgress;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\StaffManager;
use App\Modules\Onboarding\TenantProvisioner;
use App\Modules\Platform\Models\Announcement;
use App\Modules\Platform\Models\PlatformAdmin;
use App\Modules\Platform\TenantLifecycle;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use RuntimeException;

/**
 * Fictional companies at different points of their life, for local use. Built
 * with the same services as the screens, at past dates, so histories are real.
 */
class DemoSeeder extends Seeder
{
    public const PASSWORD = 'demo-password-1';

    public function run(TenantContext $context, TenantProvisioner $provisioner, TenantLifecycle $lifecycle, SubscriptionManager $subscriptions, CompanySettings $settings, StaffManager $staff, DemoShipments $shipments, DemoWebsite $websites): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Demo data uses a published password and must not be loaded in production.');
        }

        $this->call(DatabaseSeeder::class);
        Notification::fake();
        $real = now();

        $context->runAsPlatform(function () use ($context, $provisioner, $lifecycle, $subscriptions, $settings, $staff, $shipments, $websites, $real) {
            $admin = PlatformAdmin::query()->firstOrCreate(['email' => 'admin@example.com'], ['name' => 'Amina Farooq', 'password' => self::PASSWORD]);
            PlatformAdmin::query()->firstOrCreate(['email' => 'support@example.com'], ['name' => 'Jonas Weber', 'password' => self::PASSWORD]);
            Auth::guard('platform')->setUser($admin);

            // name, slug, country, city, owner, plan, interval, days since sign-up, colours, end state
            $companies = [
                ['Karakoram Express', 'karakoram', 'PK', 'Lahore', 'Bilal Ahmed', 'Professional', 'annual', 77, ['#1d5c3a', '#f2b233'], 'paid'],
                ['Delta Parcel Service', 'delta-parcel', 'EG', 'Alexandria', 'Mona Hassan', 'Starter', 'monthly', 70, null, 'paid'],
                ['Baltica Kurier', 'baltica', 'PL', 'Gdynia', 'Piotr Zielinski', 'Business', 'monthly', 58, ['#24408e', '#ff8a3d'], 'paid'],
                ['Harbour City Couriers', 'harbour-city', 'AU', 'Newcastle', 'Grace Nguyen', 'Starter', 'monthly', 51, null, 'suspended'],
                ['Savanna Swift', 'savanna-swift', 'KE', 'Nakuru', 'Daniel Otieno', 'Professional', 'monthly', 48, null, 'grace'],
                ['Marisol Envios', 'marisol', 'MX', 'Veracruz', 'Lucia Torres', 'Enterprise', 'annual', 30, ['#7a1f3d', '#e8a33d'], 'paid'],
                ['Tanjung Kargo', 'tanjung', 'ID', 'Semarang', 'Rizky Pratama', 'Starter', 'monthly', 12, null, 'trial'],
                ['Highland Dispatch', 'highland', 'GB', 'Inverness', 'Fiona MacRae', 'Professional', 'annual', 6, null, 'trial'],
                ['Oasis Freight Line', 'oasis-freight', 'AE', 'Sharjah', 'Khalid Al Mansoori', 'Business', 'annual', 2, null, 'pending'],
                ['Volta Riders', 'volta', 'GH', 'Kumasi', 'Abena Mensah', 'Starter', 'monthly', 1, null, 'pending'],
            ];

            foreach ($companies as [$name, $slug, $country, $city, $owner, $planName, $interval, $age, $colors, $state]) {
                Carbon::setTestNow($real->copy()->subDays($age)->setTime(9, 20));
                $plan = Plan::query()->where('name', $planName)->with('prices')->firstOrFail();
                $interval = BillingInterval::from($interval);
                $email = str($owner)->before(' ')->lower().'@'.$slug.'.example';
                $tenant = $provisioner->create(['company_name' => $name, 'slug' => $slug, 'country' => $country, 'owner_name' => $owner, 'email' => $email, 'phone' => '+000 555 0100'], $plan, $interval);

                if ($state === 'pending') {
                    continue;
                }

                Carbon::setTestNow(now()->addHours(5));
                $tenant = $lifecycle->approve($tenant, $plan, $interval, $plan->priceFor('USD', $interval), trial: true);
                $this->setUp($context, $settings, $staff, $tenant, $city, $colors);

                if ($state !== 'trial') {
                    $this->pay($subscriptions, $tenant, $real, stopAtGrace: $state === 'grace');
                }

                $shipments->build($tenant, $real);
                $websites->build($tenant, $real);

                if ($state === 'suspended') {
                    Carbon::setTestNow($real->copy()->subDays(3));
                    $lifecycle->suspend($tenant, 'Company registration documents have expired.');
                }
            }

            Carbon::setTestNow();
            Announcement::create(['title' => 'Planned maintenance on Sunday', 'body' => 'The system will be read-only for about 20 minutes from 02:00 UTC.', 'level' => 'info', 'starts_at' => now()->subHour(), 'ends_at' => now()->addDays(5), 'created_by' => $admin->id]);
        });
        Auth::guard('platform')->forgetUser();
        Carbon::setTestNow();
    }

    /** @param  array{string, string}|null  $colors */
    private function setUp(TenantContext $context, CompanySettings $settings, StaffManager $staff, Tenant $tenant, string $city, ?array $colors): void
    {
        $context->run($tenant, function () use ($settings, $staff, $tenant, $city, $colors) {
            $owner = User::query()->firstOrFail();
            $owner->forceFill(['password' => self::PASSWORD, 'email_verified_at' => now(), 'last_login_at' => now()])->save();
            Auth::guard('web')->setUser($owner);

            $settings->update($tenant, 'profile', ['address' => '14 Station Road', 'city' => $city]);

            if ($colors) {
                $settings->update($tenant, 'branding', ['brand_color' => $colors[0], 'accent_color' => $colors[1]]);
            }

            foreach (array_keys(SetupProgress::steps()) as $step) {
                SetupProgress::complete($tenant, $step);
            }

            foreach ([['Sara Malik', 'administrator', 'Office manager'], ['Omar Haddad', 'operations_manager', 'Operations'], ['Lin Chen', 'finance_manager', 'Finance'], ['Peter Novak', 'booking_officer', 'Counter'], ['Rosa Keller', 'dispatch_officer', 'Dispatch']] as $i => [$name, $role, $title]) {
                $user = $staff->invite($owner, ['name' => $name, 'email' => str($name)->before(' ')->lower().'@'.$tenant->slug.'.example', 'job_title' => $title], [Role::query()->where('key', $role)->value('ulid')]);

                // Peter has not accepted the invitation yet.
                if ($i !== 3) {
                    $user->forceFill(['password' => self::PASSWORD])->save();
                }
            }
            Auth::guard('web')->forgetUser();
        });
    }

    /** Pays each period on the day it is due, up to today. */
    private function pay(SubscriptionManager $manager, Tenant $tenant, Carbon $real, bool $stopAtGrace): void
    {
        $subscription = Subscription::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $number = 1;

        while ($subscription->current_period_end->lessThan($real)) {
            Carbon::setTestNow($subscription->current_period_end->copy()->subHour());
            $next = $subscription->billing_interval->advance($subscription->current_period_end->copy());

            if ($stopAtGrace && $number > 1 && $next->greaterThan($real)) {
                Carbon::setTestNow($real);
                $manager->advance($subscription, $real);

                return;
            }

            $subscription = $manager->renew($subscription, $subscription->current_period_end->toIso8601String(), sprintf('BT-%s-%03d', strtoupper(substr($tenant->slug, 0, 3)), $number++));
        }
    }
}
