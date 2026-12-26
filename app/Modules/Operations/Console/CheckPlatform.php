<?php

namespace App\Modules\Operations\Console;

use App\Core\Health\HealthController;
use App\Core\Settings\PlatformSettings;
use App\Modules\Billing\Gateways\Stripe;
use App\Modules\Operations\Models\Backup;
use App\Modules\Platform\Models\PlatformAdmin;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Is this server ready for real companies? Reads only. */
class CheckPlatform extends Command
{
    protected $signature = 'platform:check';

    protected $description = 'List what is missing before real companies can use this server';

    public function handle(TenantContext $context, HealthController $health, PlatformSettings $settings): int
    {
        $context->enterPlatform();
        $local = fn (string $disk) => config("filesystems.disks.{$disk}.driver") === 'local';
        $url = (string) config('app.url');
        $admins = PlatformAdmin::query()->where('is_active', true);
        $extensions = array_filter(['bcmath', 'curl', 'gd', 'intl', 'mbstring', 'pdo_mysql', 'redis', 'sodium', 'zip'], fn ($e) => ! extension_loaded($e));
        // name => [good, must, what to do]
        $checks = [
            'Production mode' => [app()->isProduction() && ! config('app.debug'), true, 'Set APP_ENV=production and APP_DEBUG=false.'],
            'PHP' => [version_compare(PHP_VERSION, '8.3', '>=') && $extensions === [], true, 'Missing: '.(implode(', ', $extensions) ?: 'PHP 8.3 or later').'.'],
            'MySQL 8' => [version_compare((string) DB::scalar('select version()'), '8.0', '>='), true, 'Use MySQL 8.0 or later.'],
            'Memory of MySQL' => [(int) DB::scalar('select @@innodb_buffer_pool_size') >= 1073741824, false, 'innodb_buffer_pool_size is small. Give it half of the memory of a server that runs everything.'],
            'Tables' => [DB::table('migrations')->count() >= count(glob(database_path('migrations/*.php')) ?: []), true, 'Run php artisan migrate --force.'],
            'Secure addresses' => [str_starts_with($url, 'https://') && config('session.secure'), true, 'APP_URL must begin with https:// and SESSION_SECURE_COOKIE must be true.'],
            'Domain' => [! str_contains((string) config('platform.central_domain'), 'localhost') && config('session.domain') === null, true, 'Set CENTRAL_DOMAIN to your domain, and leave SESSION_DOMAIN alone.'],
            'Redis for cache, sessions and work' => [config('cache.default') === 'redis' && config('session.driver') === 'redis' && config('queue.default') === 'redis', true, 'Set CACHE_STORE, SESSION_DRIVER and QUEUE_CONNECTION to redis.'],
            'Email' => [! in_array(config('mail.default'), ['log', 'array'], true), true, 'No email leaves this server. Set MAIL_*.'],
            'Live pages' => [config('broadcasting.default') === 'reverb', false, 'Set BROADCAST_CONNECTION=reverb and REVERB_APP_*.'],
            'Files outside this server' => [! $local((string) config('tenancy.disk')), false, 'Set TENANT_DISK=s3 before you use a second server.'],
            'Backup outside this server' => [! $local((string) config('backup.disk')), true, 'Set BACKUP_DISK=backups-s3 and its bucket.'],
            'Encrypted backups' => [(string) config('backup.password') !== '', true, 'Set BACKUP_PASSWORD and keep it somewhere else too.'],
            'A backup of last night' => [Backup::query()->where('state', 'done')->where('finished_at', '>', now()->subHours((int) config('backup.max_age_hours')))->exists(), true, 'Run php artisan backup:run.'],
            'A backup that was restored' => [Backup::query()->where('checked_at', '>', now()->subDays(8))->exists(), true, 'Run php artisan backup:check.'],
            'Two-factor sign-in of admins' => [(clone $admins)->exists() && (clone $admins)->whereNull('two_factor_at')->doesntExist(), true, 'Each admin sets it up under Profile. Then require it under Settings.'],
            'Bank details or card payments' => [filled($settings->get('bank_details')) || (Stripe::account()?->is_active && ! Stripe::account()->is_test), true, 'Companies cannot know how to pay you. See Settings.'],
            'Addresses of this server' => [filled(config('platform.server_ips')), false, 'Set SERVER_IPS so companies can connect their own domains.'],
            'No demo data' => [DB::table('platform_admins')->where('email', 'admin@example.com')->doesntExist(), true, 'This database holds the demo companies with known passwords. Start with an empty one.'],
        ];

        foreach ($health->checks() as $name => $state) {
            $checks['Works: '.$name] = [$state === 'ok', true, "See /health. {$name} does not work."];
        }

        $missing = 0;

        foreach ($checks as $name => [$good, $must, $todo]) {
            $missing += (int) (! $good && $must);
            $this->line(($good ? '<info>ok     </info>' : ($must ? '<error>missing</error>' : '<comment>advice </comment>'))."  {$name}".($good ? '' : ". {$todo}"));
        }

        $this->line('');
        $this->line($missing === 0 ? 'Ready.' : "{$missing} things are missing.");

        return $missing === 0 ? self::SUCCESS : self::FAILURE;
    }
}
