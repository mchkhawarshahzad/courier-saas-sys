<?php

namespace App\Modules\Operations\Http;

use App\Modules\Operations\RouteTimes;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class MeasureTime
{
    public function __construct(private readonly RouteTimes $times) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    /** After the answer went out, so measuring makes nobody wait. */
    public function terminate(Request $request, Response $response): void
    {
        $route = $request->route();

        if (! config('monitoring.times') || ! $route) {
            return;
        }

        try {
            $start = (float) $request->server('REQUEST_TIME_FLOAT', microtime(true));
            $this->times->add($route->getName() ?? $request->method().' '.$route->uri(), (microtime(true) - $start) * 1000, $response->getStatusCode() >= 500);
        } catch (Throwable) {
            // Numbers about the work are never worth disturbing the work.
        }
    }
}
