<?php

namespace App\Tenancy\Http;

use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Platform mode for the central and super admin hosts. */
class EnterPlatform
{
    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $this->context->runAsPlatform(fn () => $next($request));
    }
}
