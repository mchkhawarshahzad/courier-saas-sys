<?php

namespace App\Modules\Company\Http;

use App\Core\Audit\AuditLog;
use App\Modules\Billing\Entitlements;
use App\Modules\Billing\FeatureCatalogue;
use App\Modules\Platform\Models\SupportAccessGrant;
use App\Modules\Platform\SupportAccess;
use App\Tenancy\Files\StoredFile;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** Subscription, audit log and support access as the company sees them. */
class CompanyRecordsController
{
    public function __construct(private readonly TenantContext $context) {}

    public function subscription(Entitlements $entitlements): View
    {
        $tenant = $this->context->tenantOrFail();
        $subscription = $tenant->subscription()->with('plan')->first();

        return view('tenant.subscription', [
            'subscription' => $subscription,
            'events' => $subscription?->events()->with('plan')->paginate(15),
            'features' => collect(FeatureCatalogue::all())->map(fn ($f, $key) => [
                ...$f, 'key' => $key, 'value' => $entitlements->value($tenant, $key), 'used' => $entitlements->usage($tenant, $key),
            ]),
        ]);
    }

    public function audit(Request $request): View
    {
        return view('tenant.audit', self::auditData($request));
    }

    /** @return array<string, mixed> shared with the platform's audit screen */
    public static function auditData(Request $request): array
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'area' => ['nullable', 'string', 'max:40'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $timezone = app(TenantContext::class)->tenant()->timezone ?? 'UTC';
        $day = fn (string $date) => Carbon::createFromFormat('Y-m-d', $date, $timezone);

        return [
            'filters' => $filters,
            'timezone' => $timezone,
            'areas' => ['auth' => 'Sign-in', 'user' => 'Staff', 'shipment' => 'Shipments', 'branch' => 'Branches', 'merchant' => 'Merchants', 'merchant_user' => 'Merchant accounts', 'request' => 'Merchant requests', 'website' => 'Website', 'domain' => 'Domains', 'customer' => 'Customers', 'role' => 'Roles', 'settings' => 'Settings', 'subscription' => 'Subscription', 'support_access' => 'Support access', 'tenant' => 'Company status', 'plan' => 'Plans', 'admin' => 'Platform admins'],
            'logs' => AuditLog::query()->with('tenant')
                ->when($filters['q'] ?? null, fn ($q, $term) => $q->whereAny(['description', 'actor_name'], 'like', '%'.addcslashes($term, '%_\\').'%'))
                ->when($filters['area'] ?? null, fn ($q, $area) => $q->where('action', 'like', addcslashes($area, '%_\\').'.%'))
                ->when($filters['from'] ?? null, fn ($q, $date) => $q->where('created_at', '>=', $day($date)->startOfDay()->utc()))
                ->when($filters['to'] ?? null, fn ($q, $date) => $q->where('created_at', '<=', $day($date)->endOfDay()->utc()))
                ->latest('id')->simplePaginate(30)->withQueryString(),
        ];
    }

    public function supportAccess(): View
    {
        return view('tenant.support-access', ['grants' => SupportAccessGrant::query()->with(['admin', 'decider'])->latest('id')->paginate(15)]);
    }

    public function decideSupport(Request $request, SupportAccessGrant $grant, SupportAccess $support): RedirectResponse
    {
        $decision = $request->validate(['decision' => ['required', 'in:approve,deny,revoke']])['decision'];

        match ($decision) {
            'approve' => $support->approve($request->user(), $grant),
            'deny' => $support->deny($request->user(), $grant),
            default => $support->revoke($grant),
        };

        return back()->with('status', ['approve' => __('Access approved.'), 'deny' => __('Request denied.'), 'revoke' => __('Access ended.')][$decision]);
    }

    public function logo(TenantStorage $storage): Response
    {
        $file = StoredFile::query()->find($this->context->tenantOrFail()->logo_file_id);
        abort_if($file === null, 404);

        return $storage->response($file)->setPublic()->setMaxAge(86400);
    }
}
