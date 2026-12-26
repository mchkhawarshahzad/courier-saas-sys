<?php

namespace App\Modules\Identity\Http;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Billing\Entitlements;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\StaffManager;
use App\Modules\Identity\TwoFactor;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class StaffController
{
    public function __construct(private readonly StaffManager $staff, private readonly TenantContext $context) {}

    public function index(Request $request, Entitlements $entitlements): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', 'string', 'max:26'],
            'state' => ['nullable', Rule::in(['active', 'invited', 'inactive'])],
        ]);

        $users = User::query()->staff()->with('roles')
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->whereAny(['name', 'email', 'phone', 'job_title'], 'like', '%'.addcslashes($term, '%_\\').'%'))
            ->when($filters['role'] ?? null, fn ($q, $role) => $q->whereHas('roles', fn ($q) => $q->where('ulid', $role)))
            ->when($filters['state'] ?? null, fn ($q, $state) => match ($state) {
                'active' => $q->where('is_active', true)->whereNotNull('password'),
                'invited' => $q->where('is_active', true)->whereNull('password'),
                default => $q->where('is_active', false),
            })
            ->orderBy('name')->paginate(25)->withQueryString();

        $tenant = $this->context->tenantOrFail();

        return view('tenant.staff.index', [
            'users' => $users,
            'filters' => $filters,
            'roles' => Role::query()->where('audience', 'staff')->orderBy('name')->get(),
            'used' => $entitlements->usage($tenant, 'staff_users'),
            'limit' => $entitlements->value($tenant, 'staff_users'),
        ]);
    }

    public function create(Request $request): View
    {
        return view('tenant.staff.form', ['user' => new User, 'roles' => $this->staff->rolesAssignableBy($request->user()), 'mayManage' => true, ...$this->branches($request, null)]);
    }

    public function store(Request $request): RedirectResponse
    {
        [$details, $roles, $branches] = $this->validated($request, null);
        $user = $this->staff->invite($request->user(), $details, $roles, $branches);

        return redirect()->route('tenant.staff.index')->with('status', __('Invitation sent to :email.', ['email' => $user->email]));
    }

    public function edit(Request $request, User $user): View
    {
        abort_unless($user->type === UserType::Staff, 404);

        return view('tenant.staff.form', [
            'user' => $user,
            'roles' => $this->staff->rolesAssignableBy($request->user()),
            ...$this->branches($request, $user),
            'mayManage' => $request->user()->hasPermission('users.update') && $this->staff->mayManage($request->user(), $user),
        ]);
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        abort_unless($user->type === UserType::Staff, 404);
        [$details, $roles, $branches] = $this->validated($request, $user);
        $this->staff->update($request->user(), $user, $details, $roles, $branches);

        return redirect()->route('tenant.staff.index')->with('status', __(':name saved.', ['name' => $user->name]));
    }

    public function active(Request $request, User $user): RedirectResponse
    {
        abort_unless($user->type === UserType::Staff, 404);
        $active = $request->validate(['active' => ['required', 'boolean']])['active'];
        $this->staff->setActive($request->user(), $user, (bool) $active);

        return back()->with('status', $active ? __(':name can sign in again.', ['name' => $user->name]) : __(':name is deactivated and signed out.', ['name' => $user->name]));
    }

    public function invite(Request $request, User $user): RedirectResponse
    {
        abort_unless($user->type === UserType::Staff, 404);
        $this->staff->resendInvitation($request->user(), $user);

        return back()->with('status', __('Invitation sent to :email.', ['email' => $user->email]));
    }

    public function resetTwoFactor(Request $request, User $user, TwoFactor $twoFactor): RedirectResponse
    {
        abort_unless($user->type === UserType::Staff, 404);
        $this->staff->assertMayManage($request->user(), $user);

        if ($request->user()->is($user)) {
            throw new DomainRuleViolation(__('You cannot do this for your own account.'));
        }

        $twoFactor->off($user, byPerson: false);

        return back()->with('status', __('Two-factor sign-in is off for :name.', ['name' => $user->name]));
    }

    /** @return array{branches: Collection<int, Branch>, assigned: array<string, string>} */
    private function branches(Request $request, ?User $user): array
    {
        return [
            'branches' => Branch::query()->visibleTo($request->user())->orderBy('name')->get(),
            'assigned' => $user ? Branch::query()->join('branch_user', 'branch_user.branch_id', '=', 'branches.id')->where('branch_user.user_id', $user->id)->pluck('branch_user.scope', 'branches.ulid')->all() : [],
        ];
    }

    /** @return array{0: array<string, mixed>, 1: list<string>, 2: array<string, string>} */
    private function validated(Request $request, ?User $user): array
    {
        $request->merge(['email' => mb_strtolower((string) $request->input('email'))]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:191', Rule::unique('users')->ignore($user?->id)
                ->where('tenant_id', $this->context->idOrFail())->where('type', 'staff')],
            'phone' => ['nullable', 'string', 'max:40'],
            'job_title' => ['nullable', 'string', 'max:120'],
            'roles' => ['required', 'array'],
            'roles.*' => ['string', 'size:26', 'distinct'],
            'branches' => ['nullable', 'array'],
            'branches.*' => ['nullable', Rule::in(['branch', 'region'])],
        ]);

        return [collect($data)->except(['roles', 'branches'])->all(), array_values($data['roles']), $this->keepUnseen($request, $user, array_filter($data['branches'] ?? []))];
    }

    /**
     * Branches this person cannot see are not on their form, so those stay as they are.
     *
     * @param  array<string, string>  $chosen
     * @return array<string, string>
     */
    private function keepUnseen(Request $request, ?User $user, array $chosen): array
    {
        ['branches' => $seen, 'assigned' => $assigned] = $this->branches($request, $user);

        return $chosen + array_diff_key($assigned, $seen->pluck('id', 'ulid')->all());
    }
}
