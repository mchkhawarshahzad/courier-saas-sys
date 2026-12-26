<?php

namespace App\Modules\Privacy\Http;

use App\Modules\Identity\Models\User;
use App\Modules\Privacy\People;
use App\Modules\Privacy\Person;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A customer takes along or erases what belongs to the own account. */
class OwnDataController
{
    public function __construct(private readonly People $people) {}

    public function show(Request $request): View
    {
        return view('account.data', ['blockers' => $this->people->blockers($this->me($request))]);
    }

    public function export(Request $request): StreamedResponse
    {
        $request->validate(['current_password' => ['required', 'current_password']]);

        return PrivacyController::download($this->people->export($this->me($request)));
    }

    public function erase(Request $request): RedirectResponse
    {
        $request->validate(['current_password' => ['required', 'current_password']]);
        $this->people->erase($this->me($request));
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('tenant.account.login')->with('status', __('Your account and your data are erased.'));
    }

    private function me(Request $request): Person
    {
        /** @var User $user */
        $user = $request->user();

        return new Person([$user]);
    }
}
