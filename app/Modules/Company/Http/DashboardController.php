<?php

namespace App\Modules\Company\Http;

use App\Core\Audit\AuditLog;
use App\Modules\Billing\Entitlements;
use App\Modules\Billing\FeatureCatalogue;
use App\Modules\Company\SetupProgress;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\Announcement;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DashboardController
{
    public function show(Request $request, TenantContext $context, Entitlements $entitlements): View|RedirectResponse
    {
        $tenant = $context->tenantOrFail();
        $user = $request->user();

        if ($tenant->onboarded_at === null && ! $user->isSupport() && $user->isOwner() && ! $request->session()->get('setup_deferred')) {
            return redirect()->route('tenant.setup');
        }

        $staff = User::query()->staff()->toBase()
            ->selectRaw('SUM(is_active = 1 AND password IS NOT NULL) AS active, SUM(is_active = 1 AND password IS NULL) AS invited, SUM(is_active = 0) AS inactive')
            ->first();

        return view('tenant.dashboard', [
            'tenant' => $tenant,
            'staff' => $staff,
            'subscription' => $tenant->subscription()->with('plan')->first(),
            'usage' => collect(FeatureCatalogue::all())->filter(fn ($f) => $f['type'] === 'limit' && $f['phase'] === null)
                ->map(fn ($f, $key) => ['label' => $f['label'], 'used' => $entitlements->usage($tenant, $key), 'limit' => $entitlements->value($tenant, $key), 'unit' => $f['unit']]),
            'setup' => $tenant->onboarded_at ? null : SetupProgress::steps(),
            'activity' => $user->hasPermission('audit.view') ? AuditLog::query()->latest('id')->limit(8)->get() : null,
        ]);
    }

    /** Lets an owner look around before finishing setup, for this session. */
    public function deferSetup(Request $request): RedirectResponse
    {
        $request->session()->put('setup_deferred', true);

        return redirect()->route('tenant.dashboard');
    }

    public function dismissAnnouncement(Request $request, Announcement $announcement): RedirectResponse
    {
        DB::table('announcement_dismissals')->insertOrIgnore(['announcement_id' => $announcement->id, 'user_id' => $request->user()->id]);

        return back();
    }
}
