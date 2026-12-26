<?php

namespace App\Modules\Identity\Console;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\TwoFactor;
use App\Modules\Platform\Models\PlatformAdmin;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/** The way back in when the only admin has lost the phone and the recovery codes. */
class ResetTwoFactor extends Command
{
    protected $signature = 'two-factor:reset {email} {--company= : the short name in the address of the company; without it, a platform admin}';

    protected $description = 'Switch off the two-factor sign-in of one account';

    public function handle(TenantContext $context, TwoFactor $twoFactor): int
    {
        $slug = $this->option('company');
        $tenant = $slug ? $context->runAsPlatform(fn () => Tenant::query()->where('slug', $slug)->first()) : null;

        if ($slug && ! $tenant) {
            $this->error("There is no company {$slug}.");

            return self::FAILURE;
        }

        $reset = function (string $class) use ($twoFactor): int {
            $accounts = $class::query()->where('email', mb_strtolower((string) $this->argument('email')))->whereNotNull('two_factor_at')->get();
            $accounts->each(fn ($a) => $twoFactor->off($a, byPerson: false));
            $accounts->isEmpty() ? $this->error('No account with this address uses two-factor sign-in.') : $this->info('Switched off. The person was told by email.');

            return $accounts->isEmpty() ? self::FAILURE : self::SUCCESS;
        };

        return $tenant ? $context->run($tenant, fn () => $reset(User::class)) : $context->runAsPlatform(fn () => $reset(PlatformAdmin::class));
    }
}
