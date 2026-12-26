<?php

namespace App\Modules\Company\Http;

use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Http\AuthArea;
use App\Modules\Identity\Http\TwoFactorController;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\TwoFactor;
use App\Modules\Platform\Models\SupportAccessGrant;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Checked on every request to a company's panel, so deactivation, revoked
 * support access and subscription expiry all take effect at once.
 */
class EnsureStaffAccess
{
    /** Still reachable when the subscription has lapsed. */
    private const OPEN_WHEN_LAPSED = ['tenant.subscription*', 'tenant.platform-support*', 'tenant.logout', 'tenant.profile*', 'tenant.two-factor*', 'tenant.support-access*'];

    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User $user */
        $user = $request->user();

        if ((int) $request->session()->get('tenant_id') !== $this->context->idOrFail() || ! $user->is_active) {
            return $this->signOut($request, __('Please sign in again.'));
        }

        if (! in_array($user->type, [UserType::Staff, UserType::Support], true)) {
            return redirect()->to(AuthArea::homeOf($user));
        }

        if ($user->isSupport()) {
            $grant = SupportAccessGrant::query()->with('admin')->find($request->session()->get('support_grant_id'));

            if (! $grant?->isUsable() || $grant->platform_admin_id !== $user->platform_admin_id) {
                return $this->signOut($request, __('Support access has ended.'));
            }

            $user->supportGrant = $grant;

            if ($grant->access_level === 'read_only' && ! $request->isMethodSafe() && ! $request->routeIs('tenant.logout')) {
                abort(403, 'This support session is read only.');
            }
        }

        if (! TwoFactor::isOn($user) && ! $request->routeIs('tenant.two-factor*', 'tenant.logout') && TwoFactorController::isRequired($user)) {
            return redirect()->route('tenant.two-factor');
        }

        $subscription = $this->context->tenantOrFail()->subscription;

        if (! $subscription?->status->givesAccess() && ! $request->routeIs(...self::OPEN_WHEN_LAPSED)) {
            return redirect()->route('tenant.subscription');
        }

        return $next($request);
    }

    private function signOut(Request $request, string $message): Response
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('tenant.login')->with('error', $message);
    }
}
