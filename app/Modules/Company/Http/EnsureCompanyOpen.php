<?php

namespace App\Modules\Company\Http;

use App\Tenancy\Enums\TenantStatus;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Pending, suspended and closed companies get a notice on every page. */
class EnsureCompanyOpen
{
    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $status = $this->context->tenantOrFail()->status;

        return $status === TenantStatus::Active
            ? $next($request)
            : response()->view('tenant.unavailable', ['status' => $status], $status === TenantStatus::Terminated ? 410 : 403);
    }
}
