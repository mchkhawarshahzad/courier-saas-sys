<?php

namespace App\Modules\Riders\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Branches\BranchAccess;
use App\Modules\Riders\Models\Rider;
use App\Modules\Riders\Models\Vehicle;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class VehicleController
{
    public function __construct(private readonly BranchAccess $access, private readonly TenantContext $context, private readonly AuditLogger $audit) {}

    public function index(Request $request): View
    {
        $vehicles = Vehicle::query()->visibleTo($request->user())->with('branch')->orderByDesc('is_active')->orderBy('registration')->paginate(50);

        return view('tenant.vehicles', [
            'vehicles' => $vehicles, 'branches' => $this->access->workplaces($request->user()),
            'drivers' => Rider::query()->active()->with('user')->whereIn('vehicle_id', $vehicles->getCollection()->pluck('id'))->get()->groupBy('vehicle_id'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $vehicle = Vehicle::create($this->validated($request, null));
        $this->audit->record('vehicle.created', "Added the vehicle {$vehicle->registration}", $vehicle);

        return back()->with('status', __(':name added.', ['name' => $vehicle->registration]));
    }

    public function update(Request $request, Vehicle $vehicle): RedirectResponse
    {
        $data = $this->validated($request, $vehicle);

        if ($vehicle->is_active && ! $data['is_active'] && Rider::query()->active()->where('vehicle_id', $vehicle->id)->exists()) {
            throw new DomainRuleViolation(__('A rider still uses this vehicle. Give them another one first.'));
        }

        $vehicle->update($data);
        $this->audit->recordChanges('vehicle.updated', "Updated the vehicle {$vehicle->registration}", $vehicle);

        return back()->with('status', __(':name saved.', ['name' => $vehicle->registration]));
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Vehicle $vehicle): array
    {
        $request->merge(['registration' => strtoupper(trim((string) $request->input('registration')))]);
        $data = $request->validate([
            'registration' => ['required', 'string', 'max:20', Rule::unique('vehicles')->ignore($vehicle?->id)->where('tenant_id', $this->context->idOrFail())],
            'type' => ['required', Rule::in(array_keys(Vehicle::TYPES))], 'branch' => ['required', 'string', 'size:26'],
            'capacity_kg' => ['nullable', 'decimal:0,3', 'gt:0', 'max:100000'], 'capacity_pieces' => ['nullable', 'integer', 'min:1', 'max:10000'], 'is_active' => ['nullable', 'boolean'],
        ]);
        $branch = $this->access->workplaces($request->user())->firstWhere('ulid', $data['branch']) ?? throw new DomainRuleViolation(__('Choose a branch you work with.'));

        return [...collect($data)->except('branch')->all(), 'capacity_kg' => $data['capacity_kg'] ?? null, 'capacity_pieces' => $data['capacity_pieces'] ?? null, 'branch_id' => $branch->id, 'is_active' => $vehicle === null || (bool) ($data['is_active'] ?? false)];
    }
}
