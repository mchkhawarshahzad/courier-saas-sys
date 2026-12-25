<?php

namespace App\Modules\Website\Http;

use App\Modules\Identity\Http\AuthArea;
use App\Modules\Identity\Models\User;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Guards the merchant portal and the customer account on every request, so a deactivated account is out at once. */
class EnsureOwnArea
{
    public function __construct(private readonly TenantContext $context, private readonly AuthArea $area) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User $user */
        $user = $request->user();

        if ((int) $request->session()->get('tenant_id') !== $this->context->idOrFail() || ! $user->is_active) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->to($this->area->route('login'))->with('error', __('Please sign in again.'));
        }

        return $user->type === $this->area->type() ? $next($request) : redirect()->to(AuthArea::homeOf($user));
    }
}
