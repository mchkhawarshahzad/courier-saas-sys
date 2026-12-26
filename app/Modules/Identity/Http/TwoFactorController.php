<?php

namespace App\Modules\Identity\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Settings\PlatformSettings;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\TwoFactor;
use App\Modules\Platform\Models\PlatformAdmin;
use App\Modules\Shipments\Codes;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** The second step of a sign-in, and the page on which a person sets it up. */
class TwoFactorController
{
    /** Wrong codes per account, wherever they come from: five in a quarter of an hour. */
    private const MAX_ATTEMPTS = 5;

    private const MINUTES = 15;

    private const PENDING = 'second_step';

    public function __construct(private readonly AuthArea $area, private readonly TwoFactor $twoFactor, private readonly TenantContext $context) {}

    /** The password, or the link by email, was right. Nobody is signed in yet. */
    public static function ask(Request $request, AuthArea $area, TenantContext $context, User|PlatformAdmin $account, bool $remember): RedirectResponse
    {
        $request->session()->regenerate();
        $request->session()->put(self::PENDING, [
            'id' => $account->id, 'tenant' => $context->id(), 'area' => $area->isPlatform() ? 'platform' : $area->type()->value, 'remember' => $remember,
            'password' => hash('sha256', (string) $account->password), 'until' => now()->addMinutes(10)->timestamp,
        ]);

        return redirect()->to($area->route('two-factor.challenge'));
    }

    public function challenge(Request $request): View|RedirectResponse
    {
        return $this->pending($request) ? view('auth.two-factor-challenge', ['area' => $this->area]) : redirect()->to($this->area->route('login'));
    }

    public function answer(Request $request, AuditLogger $audit): RedirectResponse
    {
        $code = $request->validate(['code' => ['required', 'string', 'max:40']])['code'];
        $account = $this->pending($request);

        if ($account === null) {
            return redirect()->to($this->area->route('login'))->with('error', __('Please sign in again.'));
        }

        $this->guess($account, $code, fn () => $this->twoFactor->passes($account, $code));
        $remember = (bool) $request->session()->pull(self::PENDING)['remember'];
        $this->area->guard()->login($account->refresh(), $remember);
        SignInController::begin($request, $this->area, $this->context, $audit, 'auth.signed_in', 'Signed in with a second step');

        return redirect()->intended($this->area->route('dashboard'));
    }

    public function show(): View
    {
        $account = $this->account();
        $on = TwoFactor::isOn($account);
        $secret = $on ? null : $account->two_factor_secret;

        return view('auth.two-factor', [
            'area' => $this->area, 'account' => $account, 'on' => $on, 'secret' => $secret, 'required' => self::isRequired($account),
            'qr' => $secret ? Codes::qr(TwoFactor::address($secret, $account->email, $this->area->name())) : null,
        ]);
    }

    public function begin(Request $request): RedirectResponse
    {
        $this->checkPassword($request);
        $this->twoFactor->begin($this->account());

        return redirect()->to($this->area->route('two-factor'));
    }

    public function confirm(Request $request): RedirectResponse
    {
        $code = $request->validate(['code' => ['required', 'string', 'max:40']])['code'];
        $account = $this->account();
        $codes = [];
        $this->guess($account, $code, function () use ($account, $code, &$codes) {
            return ($codes = $this->twoFactor->confirm($account, $code)) !== null;
        });

        return redirect()->to($this->area->route('two-factor'))->with('recovery_codes', $codes)->with('status', __('Two-factor sign-in is on.'));
    }

    public function codes(Request $request): RedirectResponse
    {
        $this->checkPassword($request);

        return redirect()->to($this->area->route('two-factor'))->with('recovery_codes', $this->twoFactor->newCodes($this->account()));
    }

    public function off(Request $request): RedirectResponse
    {
        $this->checkPassword($request);
        $account = $this->account();

        if (self::isRequired($account)) {
            throw new DomainRuleViolation(__('Everybody here needs two-factor sign-in, so it cannot be switched off.'));
        }

        $this->twoFactor->off($account, byPerson: true);

        return redirect()->to($this->area->route('profile'))->with('status', __('Two-factor sign-in is off.'));
    }

    public static function isRequired(User|PlatformAdmin $account): bool
    {
        return $account instanceof PlatformAdmin
            ? (bool) app(PlatformSettings::class)->get('admins_two_factor')
            : $account->type->value === 'staff' && app(TenantContext::class)->tenantOrFail()->require_two_factor;
    }

    private function account(): User|PlatformAdmin
    {
        $account = $this->area->guard()->user();
        abort_unless(($account instanceof User || $account instanceof PlatformAdmin) && TwoFactor::isFor($account), 404);

        return $account;
    }

    private function pending(Request $request): User|PlatformAdmin|null
    {
        $p = $request->session()->get(self::PENDING);

        if (! is_array($p) || $p['until'] < now()->timestamp || $p['tenant'] !== $this->context->id() || $p['area'] !== ($this->area->isPlatform() ? 'platform' : $this->area->type()->value)) {
            return null;
        }

        /** @var User|PlatformAdmin|null $account */
        $account = $this->area->accounts()->where('is_active', true)->find($p['id']);

        // A password that was changed in between ends this attempt as well.
        return $account && TwoFactor::isOn($account) && hash_equals($p['password'], hash('sha256', (string) $account->password)) ? $account : null;
    }

    private function guess(User|PlatformAdmin $account, string $code, \Closure $check): void
    {
        $key = 'second-step:'.($account instanceof User ? 'user' : 'admin').":{$account->id}";

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            throw ValidationException::withMessages(['code' => __('Too many wrong codes. Try again in :minutes minutes.', ['minutes' => (int) ceil(RateLimiter::availableIn($key) / 60)])]);
        }

        // Counted before the answer is known, so many guesses at once do not get past the limit.
        RateLimiter::hit($key, self::MINUTES * 60);

        if (! $check()) {
            throw ValidationException::withMessages(['code' => __('This code is not right, or was used already. Wait for the next one.')]);
        }

        RateLimiter::clear($key);
    }

    private function checkPassword(Request $request): void
    {
        $request->validate(['current_password' => ['required', 'current_password:'.($this->area->isPlatform() ? 'platform' : 'web')]]);
    }
}
