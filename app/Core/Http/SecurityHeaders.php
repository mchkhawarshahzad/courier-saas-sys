<?php

namespace App\Core\Http;

use App\Core\Support\LiveUpdates;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Vite::useCspNonce();
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        // Riders and dispatchers save where a parcel was handed over. Everywhere else the browser refuses.
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation='.($request->is('rider', 'rider/*', 'app/stops/*', 'app/shipments/*/hand-over', 'app/returns/*') ? '(self)' : '()'));

        // The Vite dev server injects its own scripts and socket, so the policy applies to built assets.
        if (! Vite::isRunningHot()) {
            $response->headers->set('Content-Security-Policy', implode('; ', [
                "default-src 'self'",
                "script-src 'self' 'nonce-{$nonce}'",
                "style-src 'self' 'unsafe-inline'",
                "img-src 'self' data: blob: {$this->tiles()}",
                "font-src 'self' data:",
                "connect-src 'self' ".LiveUpdates::sources($request),
                "object-src 'none'",
                "base-uri 'self'",
                "frame-ancestors 'none'",
            ]));
        }

        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }

    /** The map of branches loads its background from the configured tile server. */
    private function tiles(): string
    {
        $url = (string) config('platform.map_tiles');
        $host = parse_url(str_replace(['{s}', '{z}', '{x}', '{y}'], ['a', '0', '0', '0'], $url), PHP_URL_HOST);

        return $host ? 'https://'.(str_contains($url, '{s}') ? '*.'.explode('.', $host, 2)[1] : $host) : '';
    }
}
