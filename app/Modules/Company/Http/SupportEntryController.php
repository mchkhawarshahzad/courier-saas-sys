<?php

namespace App\Modules\Company\Http;

use App\Core\Audit\AuditLogger;
use App\Modules\Platform\SupportAccess;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class SupportEntryController
{
    public function __invoke(Request $request, string $token, SupportAccess $support, TenantContext $context, AuditLogger $audit): RedirectResponse
    {
        $user = $support->enter($token);
        abort_if($user === null, 403, 'This support link is no longer valid. Open a new one from the platform panel.');

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put(['tenant_id' => $context->id(), 'support_grant_id' => $user->supportGrant->id]);
        $audit->record('support_access.entered', "{$user->supportGrant->admin->name} entered with approved support access", $user->supportGrant, actor: $user);

        return redirect()->route('tenant.dashboard');
    }
}
