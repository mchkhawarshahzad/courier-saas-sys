<?php

namespace App\Modules\Identity\Http;

use App\Core\Audit\AuditLogger;
use App\Modules\Website\Site;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SignInController
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(private readonly AuthArea $area) {}

    public function create(): View|RedirectResponse
    {
        // Merchants and customers sign in on a page of the website.
        if ($this->area->isPublic()) {
            request()->session()->reflash();

            return redirect()->to(app(Site::class)->to($this->area->type()->value.'-login'));
        }

        return view('auth.login', ['area' => $this->area]);
    }

    public function store(Request $request, AuditLogger $audit, TenantContext $context): RedirectResponse
    {
        $credentials = $request->validate(['email' => ['required', 'email', 'max:191'], 'password' => ['required', 'string', 'max:200']]);
        $key = $this->area->throttleKey($credentials['email'], $request->ip());

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            throw ValidationException::withMessages(['email' => __('Too many attempts. Try again in :seconds seconds.', ['seconds' => RateLimiter::availableIn($key)])]);
        }

        if (! $this->area->guard()->attempt([...$credentials, ...$this->area->conditions()], $request->boolean('remember'))) {
            RateLimiter::hit($key);

            throw ValidationException::withMessages(['email' => __('The email or password is not correct.')]);
        }

        RateLimiter::clear($key);
        self::begin($request, $this->area, $context, $audit, 'auth.signed_in', 'Signed in');

        return redirect()->intended($this->area->route('dashboard'));
    }

    /** What every successful sign-in does, whether by password or by a set-password link. */
    public static function begin(Request $request, AuthArea $area, TenantContext $context, AuditLogger $audit, string $action, string $description): void
    {
        $request->session()->regenerate();
        $request->session()->put('tenant_id', $context->id());
        $request->session()->forget('support_grant_id');
        $account = $area->guard()->user();
        $account->forceFill(['last_login_at' => now()])->saveQuietly();
        $audit->record($action, $description, $account, actor: $account);
    }

    public function destroy(Request $request): RedirectResponse
    {
        $this->area->guard()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->to($this->area->route('login'));
    }
}
