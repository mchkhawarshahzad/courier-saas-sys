<?php

namespace App\Modules\Merchants\Http\Portal;

use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\MerchantTeam;
use App\Modules\Merchants\Models\Merchant;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The people of one merchant. */
class TeamController
{
    public function __construct(private readonly MerchantTeam $team) {}

    public function index(Request $request): View
    {
        return view('portal.team', [
            'people' => User::query()->people()->with('roles')->where('type', UserType::Merchant)->where('merchant_id', $request->user()->merchant_id)->orderBy('name')->get(),
            'roles' => $this->team->roles(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->invite($request, $request->user()->merchant);

        return back()->with('status', __('Invitation sent to :email.', ['email' => $request->input('email')]));
    }

    /** The company opens an account for a merchant. */
    public function storeFor(Request $request, Merchant $merchant): RedirectResponse
    {
        abort_unless(Merchant::query()->visibleTo($request->user())->whereKey($merchant->id)->exists(), 404);
        $this->invite($request, $merchant);

        return back()->with('status', __('Invitation sent to :email.', ['email' => $request->input('email')]));
    }

    public function update(Request $request, User $person): RedirectResponse
    {
        $this->colleague($request, $person);
        $data = $request->validate(['name' => ['required', 'string', 'max:120'], 'phone' => ['nullable', 'string', 'max:40'], 'role' => ['required', 'string', 'size:26']]);
        $this->team->update($request->user(), $person, collect($data)->except('role')->all(), $data['role']);

        return back()->with('status', __(':name saved.', ['name' => $person->name]));
    }

    public function active(Request $request, User $person): RedirectResponse
    {
        $this->colleague($request, $person);
        $active = $request->validate(['active' => ['required', 'boolean']])['active'];
        $this->team->setActive($request->user(), $person, (bool) $active);

        return back()->with('status', $active ? __(':name can sign in again.', ['name' => $person->name]) : __(':name is deactivated and signed out.', ['name' => $person->name]));
    }

    public function resend(Request $request, User $person): RedirectResponse
    {
        $this->colleague($request, $person);
        $this->team->resend($person);

        return back()->with('status', __('Invitation sent to :email.', ['email' => $person->email]));
    }

    private function invite(Request $request, Merchant $merchant): void
    {
        $request->merge(['email' => mb_strtolower((string) $request->input('email'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'phone' => ['nullable', 'string', 'max:40'], 'role' => ['required', 'string', 'size:26'],
            'email' => ['required', 'email:rfc', 'max:191', Rule::unique('users')->where('tenant_id', app(TenantContext::class)->idOrFail())->where('type', 'merchant')],
        ], ['email.unique' => __('This address already has an account.')]);
        $this->team->invite($request->user(), $merchant, collect($data)->except('role')->all(), $data['role']);
    }

    private function colleague(Request $request, User $person): void
    {
        abort_unless($person->type === UserType::Merchant && ! $person->is_service && $person->merchant_id === $request->user()->merchant_id, 404);
    }
}
