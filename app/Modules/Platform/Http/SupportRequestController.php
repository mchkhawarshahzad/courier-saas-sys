<?php

namespace App\Modules\Platform\Http;

use App\Modules\Platform\Models\SupportAccessGrant;
use App\Modules\Platform\SupportAccess;
use App\Tenancy\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SupportRequestController
{
    public function __construct(private readonly SupportAccess $support) {}

    public function index(): View
    {
        return view('platform.support-access', ['grants' => SupportAccessGrant::query()->with(['tenant', 'admin'])->latest('id')->paginate(25)]);
    }

    public function store(Request $request, Tenant $tenant): RedirectResponse
    {
        $data = $request->validate([
            'access_level' => ['required', Rule::in(array_keys(SupportAccessGrant::LEVELS))],
            'minutes' => ['required', 'integer', Rule::in(config('platform.support_access_minutes'))],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);
        $this->support->request($request->user('platform'), $tenant, $data['access_level'], (int) $data['minutes'], $data['reason']);

        return back()->with('status', "Request sent. {$tenant->name} has to approve it before you can enter.");
    }

    public function enter(Request $request, SupportAccessGrant $grant): RedirectResponse
    {
        return redirect()->away($this->support->entryUrl($request->user('platform'), $grant));
    }

    public function end(SupportAccessGrant $grant): RedirectResponse
    {
        $this->support->revoke($grant);

        return back()->with('status', 'Access ended.');
    }
}
