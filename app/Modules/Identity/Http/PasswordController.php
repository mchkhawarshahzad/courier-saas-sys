<?php

namespace App\Modules\Identity\Http;

use App\Core\Audit\AuditLogger;
use App\Modules\Identity\AccountTokens;
use App\Modules\Identity\Notifications\PasswordResetLink;
use App\Modules\Identity\TwoFactor;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/** Forgotten passwords, and choosing a password from an emailed link. */
class PasswordController
{
    public function __construct(private readonly AuthArea $area, private readonly AccountTokens $tokens) {}

    public function forgot(): View
    {
        return view('auth.forgot', ['area' => $this->area]);
    }

    /** Answers the same whether or not the address exists. */
    public function email(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:191']]);
        $account = $this->area->accounts()->where('email', $data['email'])->where('is_active', true)->first();
        $account?->notify(new PasswordResetLink($this->tokens->issue($account, AccountTokens::RESET)));

        return back()->with('status', __('If that address has an account, a link is on its way. It is valid for :minutes minutes.', ['minutes' => config('platform.reset_expires_minutes')]));
    }

    public function edit(string $token): View
    {
        return view('auth.set-password', ['area' => $this->area, 'token' => $token, 'account' => $this->tokens->account($token, $this->area->type())]);
    }

    public function update(Request $request, string $token, TenantContext $context, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['password' => ['required', 'confirmed', 'max:200', Password::defaults()]]);
        $account = $this->tokens->redeem($token, $data['password'], $this->area->type());

        if ($account === null) {
            return redirect()->to($this->area->route('password.edit', $token));
        }

        // The link proves the mailbox, not the phone.
        if (TwoFactor::isOn($account)) {
            return TwoFactorController::ask($request, $this->area, $context, $account, false);
        }

        $this->area->guard()->login($account);
        SignInController::begin($request, $this->area, $context, $audit, 'auth.password_set', 'Chose a new password by email link');

        return redirect()->to($this->area->route('dashboard'));
    }
}
