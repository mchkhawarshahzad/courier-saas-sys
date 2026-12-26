<?php

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Http\SecurityHeaders;
use App\Modules\Api\Http\ApiAccess;
use App\Modules\Billing\Http\StripeHookController;
use App\Modules\Identity\Http\AuthArea;
use App\Modules\Identity\Models\User;
use App\Modules\Operations\Http\MeasureTime;
use App\Modules\Operations\Issues;
use App\Modules\RiderApp\Http\RiderApi;
use App\Tenancy\Http\EnterPlatform;
use App\Tenancy\Http\ResolveTenant;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        commands: __DIR__.'/../routes/console.php',
        using: function () {
            $central = config('platform.central_domain');

            // Liveness, on any host. Readiness is /health on the central domain.
            Route::get('/up', fn () => response('ok', 200, ['Content-Type' => 'text/plain']))->name('up');

            // Payment messages: no session and no form token, a signature instead.
            Route::domain($central)->middleware([EnterPlatform::class, 'throttle:600,1'])->post('/hooks/stripe', StripeHookController::class)->name('central.hooks.stripe');
            Route::domain($central)->middleware([EnterPlatform::class, 'web'])->name('central.')
                ->group(base_path('routes/central.php'));
            Route::domain(config('platform.admin_subdomain').'.'.$central)->middleware([EnterPlatform::class, 'web'])->name('platform.')
                ->group(base_path('routes/platform.php'));
            Route::middleware([ResolveTenant::class, RiderApi::class])->prefix('api/rider/v1')->name('rider-api.')
                ->group(base_path('routes/rider-api.php'));
            Route::middleware([ResolveTenant::class, ApiAccess::class])->prefix('api/v1')->name('api.')
                ->group(base_path('routes/api_v1.php'));
            Route::middleware(ResolveTenant::class)->name('hooks.')->group(base_path('routes/hooks.php'));
            // Every other host must belong to a company, or ResolveTenant answers 404.
            Route::middleware([ResolveTenant::class, 'web'])->name('tenant.')
                ->group(base_path('routes/tenant.php'));
        },
    )
    ->withCommands([
        __DIR__.'/../app/Modules/Api/Console',
        __DIR__.'/../app/Modules/Billing/Console',
        __DIR__.'/../app/Modules/Carriers/Console',
        __DIR__.'/../app/Modules/Support/Console',
        __DIR__.'/../app/Modules/Dispatch/Console',
        __DIR__.'/../app/Modules/Sla/Console',
        __DIR__.'/../app/Modules/Messaging/Console',
        __DIR__.'/../app/Modules/Finance/Console',
        __DIR__.'/../app/Modules/Identity/Console',
        __DIR__.'/../app/Modules/Operations/Console',
        __DIR__.'/../app/Modules/Platform/Console',
        __DIR__.'/../app/Modules/Privacy/Console',
        __DIR__.'/../app/Modules/Reports/Console',
        __DIR__.'/../app/Modules/RiderApp/Console',
        __DIR__.'/../app/Modules/Shipments/Console',
        __DIR__.'/../app/Modules/Shops/Console',
        __DIR__.'/../app/Modules/Website/Console',
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        $middleware->append(MeasureTime::class);
        // The tenant must be known before sessions, sign-in and route binding.
        $middleware->prependToPriorityList(EncryptCookies::class, ResolveTenant::class);
        $middleware->prependToPriorityList(EncryptCookies::class, EnterPlatform::class);
        $middleware->redirectGuestsTo(fn () => app(AuthArea::class)->route('login'));
        $middleware->redirectUsersTo(fn (Request $request) => ($user = $request->user('web')) instanceof User ? AuthArea::homeOf($user) : app(AuthArea::class)->route('dashboard'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
        $exceptions->dontReport(DomainRuleViolation::class);
        $exceptions->report(function (Throwable $e) {
            app(Issues::class)->error($e);
        });
        $exceptions->render(fn (DomainRuleViolation $e, Request $request) => $request->expectsJson()
            ? response()->json(['message' => $e->getMessage()], 422)
            : back()->withInput($request->except(['password', 'password_confirmation', 'current_password']))->with('error', $e->getMessage()));
    })->create();
