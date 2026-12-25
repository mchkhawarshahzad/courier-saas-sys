<?php

namespace App\Modules\Api\Http;

use App\Modules\Api\ApiKeys;
use App\Modules\Api\Models\ApiKey;
use App\Modules\Billing\Entitlements;
use App\Modules\Billing\Exceptions\LimitReached;
use App\Modules\Merchants\Enums\MerchantStatus;
use App\Tenancy\Enums\TenantStatus;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** The door of the API: whose key it is, whether it may knock now, and one line in the log for every request. */
class ApiAccess
{
    public const PER_MINUTE = 120;

    public function __construct(private readonly TenantContext $context, private readonly ApiKeys $keys, private readonly Entitlements $entitlements) {}

    public function handle(Request $request, Closure $next): Response
    {
        $started = hrtime(true);
        $request->headers->set('Accept', 'application/json');
        $request->attributes->set('request_id', $id = (string) Str::uuid());
        $before = app()->getLocale();
        app()->setLocale('en');
        $key = $this->keys->find((string) $request->bearerToken());

        try {
            $response = $this->shaped($this->answer($request, $next, $key));
        } finally {
            app()->setLocale($before);
        }

        $response->headers->set('X-Request-Id', $id);
        $response->headers->set('Cache-Control', 'no-store, private');

        if ($key !== null) {
            $this->log($request, $response, $key, $id, (int) ((hrtime(true) - $started) / 1e6));
        }

        return $response;
    }

    private function answer(Request $request, Closure $next, ?ApiKey $key): Response
    {
        $tenant = $this->context->tenantOrFail();

        if ($key === null || ! $key->user->is_active) {
            // Guessing is slowed down by address. A key has 48 random characters, so this only keeps the noise away.
            return RateLimiter::attempt('api-guess:'.$request->getHost().':'.$request->ip(), 60, fn () => true)
                ? ApiError::response(401, 'unauthenticated', 'Send a valid key: "Authorization: Bearer ck_…". It may be revoked or past its end date.')
                : ApiError::response(429, 'too_many_requests', 'Too many requests without a valid key.');
        }

        if ($tenant->status !== TenantStatus::Active || $key->merchant->status !== MerchantStatus::Active) {
            return ApiError::response(403, 'account_closed', 'This account is not active at the moment.');
        }

        $bucket = 'api:'.$key->id;

        if (RateLimiter::tooManyAttempts($bucket, self::PER_MINUTE)) {
            return $this->limits(ApiError::response(429, 'too_many_requests', 'More than '.self::PER_MINUTE.' requests in a minute.'), $bucket, RateLimiter::availableIn($bucket));
        }

        RateLimiter::hit($bucket);

        try {
            $this->entitlements->useApiRequest($tenant);
        } catch (LimitReached $e) {
            return $this->limits(ApiError::response(429, 'monthly_limit', $e->getMessage()), $bucket);
        }

        if ($key->last_used_at?->lt(now()->subMinute()) ?? true) {
            $key->newQuery()->whereKey($key->id)->update(['last_used_at' => now()]);
        }

        // For this request only: there is no session, and nothing is written to a cookie.
        Auth::guard('web')->setUser($key->user->setRelation('merchant', $key->merchant));
        $request->attributes->set('api_key', $key);

        return $this->limits($next($request), $bucket);
    }

    private function limits(Response $response, string $bucket, ?int $wait = null): Response
    {
        $response->headers->set('X-RateLimit-Limit', (string) self::PER_MINUTE);
        $response->headers->set('X-RateLimit-Remaining', (string) max(0, RateLimiter::remaining($bucket, self::PER_MINUTE)));

        if ($wait !== null) {
            $response->headers->set('Retry-After', (string) max(1, $wait));
        }

        return $response;
    }

    /** Errors that Laravel wrote get the shape of the API. */
    private function shaped(Response $response): Response
    {
        $status = $response->getStatusCode();

        if ($status < 400 || ($response instanceof JsonResponse && isset($response->getData(true)['code']))) {
            return $response;
        }

        $data = $response instanceof JsonResponse ? $response->getData(true) : [];
        $message = match (true) {
            $status >= 500 => 'Something went wrong on our side. Try again, and name the request id when you ask for help.',
            $status === 404 => 'Nothing here with this address or number.',
            default => $data['message'] ?? 'The request was refused.',
        };
        // A rule of the business, as opposed to a field that is wrong.
        $code = $status === 422 && ! isset($data['errors']) ? 'not_possible' : ApiError::code($status);
        $new = ApiError::response($status, $code, $message, $data['errors'] ?? []);
        $new->headers->add(array_diff_key($response->headers->all(), ['content-type' => 1, 'content-length' => 1]));

        return $new;
    }

    /** The pattern of the address without its numbers, and never a body. */
    private function log(Request $request, Response $response, ApiKey $key, string $id, int $duration): void
    {
        rescue(fn () => DB::table('api_request_logs')->insert([
            'tenant_id' => $key->tenant_id, 'api_key_id' => $key->id, 'request_id' => $id, 'method' => $request->method(), 'route' => mb_substr('/'.ltrim(Str::after($request->route()?->uri() ?? '', 'api/v1'), '/'), 0, 120),
            'status' => $response->getStatusCode(), 'code' => $response instanceof JsonResponse && $response->getStatusCode() >= 400 ? ($response->getData(true)['code'] ?? null) : null, 'duration_ms' => $duration, 'created_at' => now(),
        ]));
    }
}
