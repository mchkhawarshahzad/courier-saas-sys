<?php

namespace App\Tenancy\Http;

use App\Tenancy\Models\TenantDomain;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Finds the company from the host name. Runs before sessions, sign-in and route binding. */
class ResolveTenant
{
    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $domain = TenantDomain::query()
            ->with('tenant')
            ->where('host', strtolower($request->getHost()))
            ->whereNotNull('verified_at')
            ->first();

        abort_if($domain === null, 404);

        return $this->context->run($domain->tenant, fn () => $next($request));
    }
}
