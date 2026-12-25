<?php

namespace App\Modules\Company;

use App\Modules\Billing\Enums\SubscriptionStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Platform\Models\Announcement;
use App\Modules\Platform\Models\SupportAccessGrant;
use App\Modules\Shipments\Models\ShipmentStatus;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;

/** What surrounds every page of a company's panel. */
class CompanyShell
{
    public function __construct(private readonly TenantContext $context) {}

    /** @return array<string, mixed> */
    public function data(): array
    {
        /** @var User $user */
        $user = Auth::guard('web')->user();
        $subscription = $this->context->tenantOrFail()->subscription;
        $can = fn (?string $permission) => $permission === null || $user->hasPermission($permission);
        $open = (bool) $subscription?->status->givesAccess();

        $nav = [
            '' => [
                ['label' => 'Dashboard', 'route' => 'tenant.dashboard', 'icon' => 'speedometer2', 'can' => null, 'lapsed' => false],
            ],
            'Shipments' => [
                ['label' => 'All shipments', 'route' => 'tenant.shipments.index', 'match' => ['tenant.shipments.index', 'tenant.shipments.show', 'tenant.shipments.edit'], 'icon' => 'box-seam', 'can' => 'shipments.view', 'lapsed' => false],
                ['label' => 'Book a shipment', 'route' => 'tenant.shipments.create', 'icon' => 'plus-square', 'can' => 'shipments.create', 'lapsed' => false],
                ['label' => 'Branch counter', 'route' => 'tenant.shipments.counter', 'icon' => 'shop-window', 'can' => 'shipments.create', 'lapsed' => false],
                ['label' => 'Update many', 'route' => 'tenant.shipments.many', 'icon' => 'upc-scan', 'can' => 'shipments.view', 'any' => ShipmentStatus::PERMISSIONS, 'lapsed' => false],
                ['label' => 'Import', 'route' => 'tenant.imports.index', 'match' => 'tenant.imports.*', 'icon' => 'file-earmark-arrow-up', 'can' => 'shipments.import', 'lapsed' => false],
                ['label' => 'Reports', 'route' => 'tenant.reports.index', 'match' => 'tenant.reports.*', 'icon' => 'bar-chart', 'can' => 'reports.view', 'lapsed' => false],
            ],
            'Network' => [
                ['label' => 'Branches', 'route' => 'tenant.branches.index', 'match' => 'tenant.branches.*', 'icon' => 'building', 'can' => 'branches.view', 'lapsed' => false],
                ['label' => 'Merchants', 'route' => 'tenant.merchants.index', 'match' => 'tenant.merchants.*', 'icon' => 'shop', 'can' => 'merchants.view', 'lapsed' => false,
                    'count' => $can('merchants.approve') ? Merchant::query()->visibleTo($user)->where('status', 'pending')->count() : 0],
                ['label' => 'Services and rates', 'route' => 'tenant.operations.services', 'match' => 'tenant.operations.*', 'icon' => 'sliders', 'can' => 'operations.view', 'lapsed' => false],
            ],
            'Team' => [
                ['label' => 'Staff', 'route' => 'tenant.staff.index', 'match' => 'tenant.staff.*', 'icon' => 'people', 'can' => 'users.view', 'lapsed' => false],
                ['label' => 'Roles', 'route' => 'tenant.roles.index', 'match' => 'tenant.roles.*', 'icon' => 'person-badge', 'can' => 'roles.view', 'lapsed' => false],
            ],
            'Company' => [
                ['label' => 'Settings', 'route' => 'tenant.settings', 'icon' => 'gear', 'can' => 'settings.view', 'lapsed' => false],
                ['label' => 'Subscription', 'route' => 'tenant.subscription', 'icon' => 'credit-card', 'can' => 'subscription.view', 'lapsed' => true],
                ['label' => 'Support access', 'route' => 'tenant.support-access', 'icon' => 'life-preserver', 'can' => 'support_access.view', 'lapsed' => true,
                    'count' => $can('support_access.view') ? SupportAccessGrant::query()->where('status', 'requested')->count() : 0],
                ['label' => 'Audit log', 'route' => 'tenant.audit', 'icon' => 'journal-text', 'can' => 'audit.view', 'lapsed' => false],
            ],
        ];

        return [
            'area' => 'tenant',
            'user' => $user,
            'subtitle' => $user->isSupport() ? 'Platform support' : ($user->roles->first()->name ?? ''),
            'nav' => array_filter(array_map(
                fn ($items) => array_values(array_filter($items, fn ($item) => $can($item['can']) && array_filter($item['any'] ?? [null], $can) !== [] && ($open || $item['lapsed']))), $nav
            )),
            'actions' => array_values(array_filter([
                $open && $can('shipments.create') ? ['label' => 'Book a shipment', 'url' => route('tenant.shipments.create'), 'icon' => 'box-seam', 'key' => 'n b'] : null,
                $open && $can('shipments.create') ? ['label' => 'Book at the counter', 'url' => route('tenant.shipments.counter'), 'icon' => 'shop-window', 'key' => 'n c'] : null,
                $open && $can('merchants.manage') ? ['label' => 'Add a merchant', 'url' => route('tenant.merchants.create'), 'icon' => 'shop', 'key' => 'n m'] : null,
                $open && $can('users.create') ? ['label' => 'Invite staff', 'url' => route('tenant.staff.create'), 'icon' => 'person-plus', 'key' => 'n s'] : null,
                $open && $can('roles.manage') ? ['label' => 'New role', 'url' => route('tenant.roles.create'), 'icon' => 'shield-plus', 'key' => 'n r'] : null,
            ])),
            'search' => $open ? route('tenant.search') : null,
            'announcements' => $user->isSupport() ? collect() : Announcement::query()->live()->unseenBy($user)->latest('starts_at')->limit(3)->get(),
            'support' => $user->supportGrant,
            'grace' => $subscription?->status === SubscriptionStatus::Grace ? $subscription : null,
        ];
    }
}
