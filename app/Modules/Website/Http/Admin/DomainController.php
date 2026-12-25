<?php

namespace App\Modules\Website\Http\Admin;

use App\Modules\Billing\Entitlements;
use App\Modules\Website\DomainManager;
use App\Tenancy\Models\TenantDomain;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class DomainController
{
    public function __construct(private readonly DomainManager $domains, private readonly TenantContext $context) {}

    public function index(Entitlements $entitlements): View
    {
        $tenant = $this->context->tenantOrFail();

        return view('tenant.website.domains', [
            'domains' => $tenant->domains()->orderBy('type', 'desc')->orderBy('id')->get(), 'central' => config('platform.central_domain'), 'addresses' => $this->domains->serverAddresses(),
            'used' => $entitlements->usage($tenant, 'custom_domains'), 'limit' => $entitlements->value($tenant, 'custom_domains'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $domain = $this->domains->claim($request->validate(['host' => ['required', 'string', 'max:255']])['host']);

        return back()->with('status', __(':host added. Now set the DNS records shown below it.', ['host' => $domain->host]));
    }

    public function check(int $domain): RedirectResponse
    {
        $found = $this->find($domain);
        $verified = $this->domains->check($found);

        return back()->with($verified ? 'status' : 'error', match (true) {
            ! $verified => __('We do not see the TXT record yet. DNS changes can take some hours.'),
            ! $found->points_here => __('You own :host. It does not point here yet.', ['host' => $found->host]),
            default => __(':host is ready.', ['host' => $found->host]),
        });
    }

    public function primary(int $domain): RedirectResponse
    {
        $found = $this->find($domain);
        $this->domains->makePrimary($found);

        return back()->with('status', __(':host is now the main address.', ['host' => $found->host]));
    }

    public function destroy(int $domain): RedirectResponse
    {
        $found = $this->find($domain);
        $this->domains->remove($found);

        return back()->with('status', __(':host removed.', ['host' => $found->host]));
    }

    private function find(int $id): TenantDomain
    {
        return $this->context->tenantOrFail()->domains()->whereKey($id)->firstOrFail();
    }
}
