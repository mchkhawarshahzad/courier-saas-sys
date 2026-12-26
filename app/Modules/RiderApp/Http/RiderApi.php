<?php

namespace App\Modules\RiderApp\Http;

use App\Tenancy\Enums\TenantStatus;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Every answer to the app is JSON and in the language the app shows. "code" is for the app, "message" for the rider. */
class RiderApi
{
    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json');
        $before = app()->getLocale();
        $locale = substr((string) $request->header('X-Locale'), 0, 5);

        try {
            app()->setLocale(isset(config('platform.site_locales')[$locale]) ? $locale : 'en');

            return match (true) {
                $this->context->tenantOrFail()->status !== TenantStatus::Active => self::refuse(403, 'company_closed', __('This company is not open at the moment.')),
                version_compare((string) $request->header('X-App-Version', '1.0.0'), (string) config('platform.rider_app.min_version'), '<') => self::refuse(426, 'update', __('Please update the app. What you have recorded is kept.')),
                default => $next($request),
            };
        } finally {
            app()->setLocale($before);
        }
    }

    public static function refuse(int $status, string $code, string $message): Response
    {
        return response()->json(['code' => $code, 'message' => $message], $status);
    }
}
