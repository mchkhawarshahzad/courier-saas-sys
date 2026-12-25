<?php

namespace App\Modules\Carriers\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Support\Credentials;
use App\Modules\Carriers\CarrierCatalogue;
use App\Modules\Carriers\CarrierError;
use App\Modules\Carriers\Models\CarrierAccount;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CarrierController
{
    public function __construct(private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    public function index(): View
    {
        return view('tenant.carriers', ['accounts' => CarrierAccount::query()->orderBy('name')->get()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $carrier = $request->validate(['carrier' => ['required', Rule::in(array_keys(CarrierCatalogue::ALL))]])['carrier'];
        [$name, $credentials] = $this->validated($request, $carrier, null);
        $account = CarrierAccount::create(['carrier' => $carrier, 'name' => $name, 'credentials' => $credentials]);
        $this->audit->record('carrier.added', "Added the carrier account {$name}", $account);

        return $this->verified($account);
    }

    public function update(Request $request, CarrierAccount $account): RedirectResponse
    {
        [$name, $credentials] = $this->validated($request, $account->carrier, $account);

        // A key must not follow to another address.
        if (($credentials['address'] ?? null) !== ($account->credentials['address'] ?? null) && blank($request->input('key'))) {
            throw new DomainRuleViolation(__('Enter the secrets again, because the address has changed.'));
        }

        // Until the carrier has said yes to the new credentials the account cannot be used.
        $account->update(['name' => $name, 'credentials' => $credentials, ...($credentials === $account->credentials ? [] : ['is_active' => false, 'checked_at' => null, 'account_name' => null])]);
        $this->audit->record('carrier.updated', "Changed the carrier account {$name}", $account);

        return $this->verified($account);
    }

    public function check(CarrierAccount $account): RedirectResponse
    {
        return $this->verified($account);
    }

    public function active(Request $request, CarrierAccount $account): RedirectResponse
    {
        if ($request->boolean('active') && $account->checked_at === null) {
            throw new DomainRuleViolation(__('Check the connection first.'));
        }

        $account->update(['is_active' => $request->boolean('active')]);
        $this->audit->record('carrier.updated', ($account->is_active ? 'Switched on' : 'Switched off')." the carrier account {$account->name}", $account);

        return back()->with('status', __('Saved.'));
    }

    public function destroy(CarrierAccount $account): RedirectResponse
    {
        $this->audit->record('carrier.removed', "Removed the carrier account {$account->name}", $account);
        $account->delete();

        return back()->with('status', __('The account is removed.'));
    }

    private function verified(CarrierAccount $account): RedirectResponse
    {
        try {
            $name = $account->adapter()->check($account);
        } catch (CarrierError $e) {
            $account->update(['error' => mb_substr($e->getMessage(), 0, 500), ...($e->again ? [] : ['is_active' => false, 'checked_at' => null])]);
            throw new DomainRuleViolation(__('It does not work yet: :reason', ['reason' => $e->getMessage()]));
        }

        $account->update(['error' => null, 'checked_at' => now(), 'account_name' => $name]);

        return back()->with('status', __('Connected with :name.', ['name' => $name]));
    }

    /** @return array{0: string, 1: array<string, string>} */
    private function validated(Request $request, string $carrier, ?CarrierAccount $account): array
    {
        $fields = CarrierCatalogue::ALL[$carrier]::FIELDS;
        $d = $request->validate([
            'name' => ['required', 'string', 'max:70', Rule::unique('carrier_accounts')->where('tenant_id', $this->context->idOrFail())->ignore($account?->id)],
            ...Credentials::rules($fields, $account !== null),
        ]);

        return [$d['name'], [...($account->credentials ?? []), ...array_filter(array_map(fn ($v) => trim((string) $v), array_intersect_key($d, $fields)), filled(...))]];
    }
}
