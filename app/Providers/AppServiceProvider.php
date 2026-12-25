<?php

namespace App\Providers;

use App\Core\Settings\PlatformSettings;
use App\Modules\Branches\BranchAccess;
use App\Modules\Company\Brand;
use App\Modules\Company\CompanyShell;
use App\Modules\Platform\PlatformShell;
use App\Modules\Shipments\StatusMachine;
use App\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(PlatformSettings::class);
        $this->app->scoped(BranchAccess::class);
        $this->app->scoped(StatusMachine::class);
    }

    public function boot(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventAccessingMissingAttributes(! $this->app->isProduction());
        Paginator::useBootstrapFive();
        Password::defaults(fn () => Password::min(10)->letters()->numbers());

        RateLimiter::for('signin', fn (Request $request) => Limit::perMinute(30)->by('signin:'.$request->getHost().':'.$request->ip()));
        RateLimiter::for('signup', fn (Request $request) => Limit::perHour(10)->by('signup:'.$request->ip()));
        RateLimiter::for('tracking', fn (Request $request) => Limit::perMinute(30)->by('tracking:'.$request->getHost().':'.$request->ip()));

        // Error pages are left out: they must render even when the database is down.
        View::composer(['auth.*', 'central.*', 'platform.*', 'tenant.*', 'components.layouts.*'], function ($view) {
            $view->with('platformName', $this->app->make(PlatformSettings::class)->get('platform_name'));
        });
        View::composer('components.layouts.panel', function ($view) {
            $shell = $this->app->make(TenantContext::class)->isPlatform() ? PlatformShell::class : CompanyShell::class;
            $view->with('shell', $this->app->make($shell)->data());
        });
        View::composer(['components.layouts.base'], function ($view) {
            $view->with('brand', $this->app->make(Brand::class)->current());
        });

        // Dates are stored in UTC and shown in the company's own time zone.
        Blade::directive('time', fn (string $expression) => "<?php echo \\App\\Core\\Support\\LocalTime::html({$expression}); ?>");
    }
}
