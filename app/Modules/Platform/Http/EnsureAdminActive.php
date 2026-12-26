<?php

namespace App\Modules\Platform\Http;

use App\Modules\Identity\Http\TwoFactorController;
use App\Modules\Identity\TwoFactor;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdminActive
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user('platform')->is_active) {
            Auth::guard('platform')->logout();
            $request->session()->invalidate();

            return redirect()->route('platform.login')->with('error', 'This account is deactivated.');
        }

        if (! TwoFactor::isOn($request->user('platform')) && ! $request->routeIs('platform.two-factor*', 'platform.logout') && TwoFactorController::isRequired($request->user('platform'))) {
            return redirect()->route('platform.two-factor');
        }

        return $next($request);
    }
}
