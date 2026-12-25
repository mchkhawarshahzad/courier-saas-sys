<?php

namespace App\Modules\Company\Http;

use App\Core\Audit\AuditLog;
use App\Core\Support\Period;
use App\Modules\Billing\Entitlements;
use App\Modules\Billing\FeatureCatalogue;
use App\Modules\Branches\Models\Branch;
use App\Modules\Company\SetupProgress;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\Announcement;
use App\Modules\Reports\Figures;
use App\Modules\Reports\ReportFilters;
use App\Modules\Reports\Reports\BranchPerformance;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class DashboardController
{
    public function show(Request $request, TenantContext $context, Entitlements $entitlements, Figures $figures): View|RedirectResponse
    {
        $tenant = $context->tenantOrFail();
        $user = $request->user();

        if ($tenant->onboarded_at === null && ! $user->isSupport() && $user->isOwner() && ! $request->session()->get('setup_deferred')) {
            return redirect()->route('tenant.setup');
        }

        $staff = User::query()->staff()->toBase()
            ->selectRaw('SUM(is_active = 1 AND password IS NOT NULL) AS active, SUM(is_active = 1 AND password IS NULL) AS invited, SUM(is_active = 0) AS inactive')
            ->first();

        $shipping = null;

        if ($user->hasPermission('shipments.view')) {
            $view = $request->validate(['days' => ['nullable', Rule::in(['7', '30', '90', '365'])], 'per' => ['nullable', Rule::in(['day', 'week', 'month'])]]);
            $days = (int) ($view['days'] ?? 30);
            $per = $view['per'] ?? ($days > 90 ? 'month' : ($days > 30 ? 'week' : 'day'));
            $per = $days === 365 && $per === 'day' ? 'week' : $per; // 365 columns cannot be read
            $filters = new ReportFilters($user, Period::lastDays($days));
            $shipping = [...$figures->dashboard($filters, $per), 'money' => $figures->money($filters), 'days' => $days, 'per' => $per, 'period' => $filters->toArray(), 'started' => Shipment::query()->visibleTo($user)->exists(), 'hasBranch' => Branch::query()->visibleTo($user)->exists()];
        }

        return view('tenant.dashboard', [
            'shipping' => $shipping, 'branchColumns' => (new BranchPerformance)->columns(),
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
