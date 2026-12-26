<?php

namespace App\Providers;

use App\Core\Http\StartSession;
use App\Core\Settings\PlatformSettings;
use App\Modules\Branches\BranchAccess;
use App\Modules\Company\Brand;
use App\Modules\Company\CompanyShell;
use App\Modules\Customs\Customs;
use App\Modules\Finance\Accounts;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\PortalShell;
use App\Modules\Operations\Issues;
use App\Modules\Platform\PlatformShell;
use App\Modules\Shipments\StatusMachine;
use App\Modules\Website\Site;
use App\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Session\Middleware\StartSession as FrameworkStartSession;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Issues::class);
        $this->app->scoped(PlatformSettings::class);
        $this->app->scoped(BranchAccess::class);
        $this->app->scoped(StatusMachine::class);
        $this->app->scoped(Customs::class);
        $this->app->scoped(Site::class);
        $this->app->scoped(Accounts::class);
        $this->app->singleton(FrameworkStartSession::class, fn ($app) => new StartSession($app->make(SessionManager::class)));
    }

    public function boot(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventAccessingMissingAttributes(! $this->app->isProduction());
        DB::listen(fn (QueryExecuted $query) => app(Issues::class)->query($query));
        Paginator::useBootstrapFive();
        Password::defaults(fn () => Password::min(10)->letters()->numbers());

        RateLimiter::for('signin', fn (Request $request) => Limit::perMinute(30)->by('signin:'.$request->getHost().':'.$request->ip()));
        RateLimiter::for('rider-api', fn (Request $request) => Limit::perMinute(240)->by('rider-api:'.sha1((string) $request->bearerToken())));
        RateLimiter::for('signup', fn (Request $request) => Limit::perHour(10)->by('signup:'.$request->ip()));
        // Forms anyone can send: by address, and a ceiling for the whole site.
        RateLimiter::for('public-form', fn (Request $request) => [
            Limit::perHour(12)->by('form:'.$request->getHost().':'.$request->ip()), Limit::perHour(600)->by('form-all:'.$request->getHost()),
        ]);
        RateLimiter::for('quote', fn (Request $request) => Limit::perMinute(60)->by('quote:'.$request->getHost().':'.$request->ip()));
        RateLimiter::for('tracking', fn (Request $request) => Limit::perMinute(30)->by('tracking:'.$request->getHost().':'.$request->ip()));

        // Error pages are left out: they must render even when the database is down.
        View::composer(['auth.*', 'central.*', 'platform.*', 'tenant.*', 'site.*', 'portal.*', 'account.*', 'rider.*', 'components.layouts.*'], function ($view) {
            $view->with('platformName', $this->app->make(PlatformSettings::class)->get('platform_name'));
        });
        View::composer('components.layouts.panel', function ($view) {
            $shell = match (true) {
                $this->app->make(TenantContext::class)->isPlatform() => PlatformShell::class,
                request()->routeIs('tenant.portal.*') => PortalShell::class,
                default => CompanyShell::class,
            };
            $view->with('shell', $this->app->make($shell)->data());
        });
        View::composer(['components.layouts.base'], function ($view) {
            $view->with('brand', $this->app->make(Brand::class)->current());
        });

        // Pages of one company listen to its own channel only, and only people who may see its operations.
        Broadcast::channel('tenants.{tenant}.operations', fn (User $user, string $tenant) => $this->app->make(TenantContext::class)->tenantOrFail()->ulid === $tenant
            && ($user->hasPermission('dispatch.view') || $user->hasPermission('hub.view') || $user->hasPermission('returns.view')));

        // Dates are stored in UTC and shown in the company's own time zone.
        Blade::directive('time', fn (string $expression) => "<?php echo \\App\\Core\\Support\\LocalTime::html({$expression}); ?>");
    }
}
