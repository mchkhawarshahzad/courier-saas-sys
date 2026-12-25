<?php

namespace App\Modules\Identity\Http;

use App\Core\Audit\AuditLogger;
use App\Modules\Website\Site;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/** A signed-in person's own details and password, in any area. */
class ProfileController
{
    public function __construct(private readonly AuthArea $area, private readonly AuditLogger $audit) {}

    public function edit(): View
    {
        return view('auth.profile', ['area' => $this->area, 'account' => $this->area->guard()->user()]);
    }

    public function update(Request $request): RedirectResponse
    {
        $rules = ['name' => ['required', 'string', 'max:120']];

        if (! $this->area->isPlatform()) {
            $rules['phone'] = ['nullable', 'string', 'max:40'];
        }

        if ($this->area->hasLanguages()) {
            $rules['locale'] = ['required', Rule::in(array_keys(app(Site::class)->locales()))];
        }

        $account = $this->area->guard()->user();
        $account->fill($request->validate($rules))->save();
        $this->audit->recordChanges('profile.updated', 'Updated their own details', $account);

        return back()->with('status', __('Details saved.'));
    }

    public function password(Request $request): RedirectResponse
    {
        $guard = $this->area->isPlatform() ? 'platform' : 'web';
        $data = $request->validate([
            'current_password' => ['required', "current_password:{$guard}"],
            'password' => ['required', 'confirmed', 'max:200', Password::defaults()],
        ]);

        $account = $this->area->guard()->user();
        $account->forceFill(['password' => $data['password']])->save();
        // AuthenticateSession keeps this browser signed in and ends the others, because the hash changed.
        $this->audit->record('auth.password_changed', 'Changed their password', $account);

        return back()->with('status', __('Password changed. Other devices are signed out.'));
    }
}
