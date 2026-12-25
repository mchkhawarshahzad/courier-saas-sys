<?php

namespace App\Modules\Identity\Http;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\PermissionCatalogue;
use App\Modules\Identity\RoleManager;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class RoleController
{
    public function __construct(private readonly RoleManager $roles, private readonly TenantContext $context) {}

    public function index(): View
    {
        $roles = Role::query()->with('permissions')->withCount(['users' => fn ($q) => $q->where('is_active', true)])
            ->orderByDesc('is_system')->orderBy('id')->get();

        return view('tenant.roles.index', [
            'staffRoles' => $roles->where('audience', 'staff'),
            'portalRoles' => $roles->where('audience', 'merchant'),
            'riderRoles' => $roles->where('audience', 'rider'),
        ]);
    }

    public function create(Request $request): View
    {
        $source = Role::query()->with('permissions')->where('audience', '!=', 'rider')->where('ulid', (string) $request->query('copy'))->first();

        return $this->form($request, new Role(['audience' => $source->audience ?? ($request->query('for') === 'merchant' ? 'merchant' : 'staff')]), $source?->permissionKeys() ?? [], true);
    }

    public function store(Request $request): RedirectResponse
    {
        $audience = $request->input('audience') === 'merchant' ? 'merchant' : 'staff';
        $data = $this->validated($request, null);
        $this->roles->create($request->user(), $data['name'], $data['description'] ?? null, $data['permissions'] ?? [], $audience);

        return redirect()->route('tenant.roles.index')->with('status', __('Role :name created.', ['name' => $data['name']]));
    }

    public function edit(Request $request, Role $role): View
    {
        return $this->form($request, $role, $role->permissionKeys(), $request->user()->hasPermission('roles.manage') && $this->roles->mayEdit($request->user(), $role));
    }

    public function update(Request $request, Role $role): RedirectResponse
    {
        $data = $this->validated($request, $role);
        $this->roles->update($request->user(), $role, $data['name'], $data['description'] ?? null, $data['permissions'] ?? []);

        return redirect()->route('tenant.roles.index')->with('status', __('Role :name saved.', ['name' => $data['name']]));
    }

    public function destroy(Request $request, Role $role): RedirectResponse
    {
        $this->roles->delete($request->user(), $role);

        return redirect()->route('tenant.roles.index')->with('status', __('Role :name deleted.', ['name' => $role->name]));
    }

    /** @param  list<string>  $granted */
    private function form(Request $request, Role $role, array $granted, bool $editable): View
    {
        return view('tenant.roles.form', [
            'role' => $role,
            'granted' => $granted,
            'editable' => $editable,
            'modules' => match ($role->audience) {
                'merchant' => PermissionCatalogue::portalModules(), 'rider' => PermissionCatalogue::riderModules(), default => PermissionCatalogue::modules(),
            },
            'grantable' => match ($role->audience) {
                'merchant' => PermissionCatalogue::portalKeys(), 'rider' => PermissionCatalogue::riderKeys(), default => $request->user()->permissionKeys(),
            },
        ]);
    }

    /** @return array{name: string, description?: ?string, permissions?: list<string>} */
    private function validated(Request $request, ?Role $role): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('roles')->ignore($role?->id)->where('tenant_id', $this->context->idOrFail())],
            'description' => ['nullable', 'string', 'max:255'],
            'permissions' => ['array'],
            'permissions.*' => ['string', 'distinct', Rule::in([...PermissionCatalogue::keys(), ...PermissionCatalogue::portalKeys()])],
        ]);
    }
}
