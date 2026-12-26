<?php

namespace App\Modules\Platform;

use App\Modules\Billing\Models\PlatformInvoice;
use App\Modules\Platform\Models\PlatformTicket;
use App\Tenancy\Enums\TenantStatus;
use App\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\Auth;

/** What surrounds every page of the super admin panel. */
class PlatformShell
{
    /** @return array<string, mixed> */
    public function data(): array
    {
        return [
            'area' => 'platform',
            'user' => Auth::guard('platform')->user(),
            'subtitle' => 'Platform admin',
            'nav' => [
                '' => [
                    ['label' => 'Dashboard', 'route' => 'platform.dashboard', 'icon' => 'speedometer2'],
                    ['label' => 'Companies', 'route' => 'platform.tenants.index', 'match' => 'platform.tenants.*', 'icon' => 'buildings',
                        'count' => Tenant::query()->where('status', TenantStatus::Pending)->count()],
                ],
                'Commercial' => [
                    ['label' => 'Money', 'route' => 'platform.money.index', 'match' => 'platform.money.*', 'icon' => 'graph-up'],
                    ['label' => 'Invoices', 'route' => 'platform.invoices.index', 'match' => 'platform.invoices.*', 'icon' => 'receipt',
                        'count' => PlatformInvoice::query()->where('status', 'open')->where('due_at', '<', now())->count()],
                    ['label' => 'Plans', 'route' => 'platform.plans.index', 'match' => 'platform.plans.*', 'icon' => 'layers'],
                    ['label' => 'Add-ons', 'route' => 'platform.addons.index', 'match' => 'platform.addons.*', 'icon' => 'puzzle'],
                    ['label' => 'Discounts', 'route' => 'platform.coupons.index', 'match' => 'platform.coupons.*', 'icon' => 'percent'],
                ],
                'Operations' => [
                    ['label' => 'Tickets', 'route' => 'platform.tickets.index', 'match' => 'platform.tickets.*', 'icon' => 'chat-left-text',
                        'count' => PlatformTicket::query()->where('state', 'open')->count()],
                    ['label' => 'Usage', 'route' => 'platform.usage', 'icon' => 'activity'],
                    ['label' => 'Support access', 'route' => 'platform.support.index', 'icon' => 'life-preserver'],
                    ['label' => 'Announcements', 'route' => 'platform.announcements.index', 'match' => 'platform.announcements.*', 'icon' => 'megaphone'],
                    ['label' => 'System', 'route' => 'platform.system', 'match' => 'platform.system*', 'icon' => 'heart-pulse'],
                    ['label' => 'Audit log', 'route' => 'platform.audit', 'icon' => 'journal-text'],
                ],
                'Platform' => [
                    ['label' => 'Admins', 'route' => 'platform.admins.index', 'icon' => 'person-lock'],
                    ['label' => 'Settings', 'route' => 'platform.settings', 'icon' => 'gear'],
                ],
            ],
            'actions' => [
                ['label' => 'Add company', 'url' => route('platform.tenants.create'), 'icon' => 'building-add', 'key' => 'n c'],
                ['label' => 'New plan', 'url' => route('platform.plans.create'), 'icon' => 'layers', 'key' => 'n p'],
                ['label' => 'New announcement', 'url' => route('platform.announcements.create'), 'icon' => 'megaphone', 'key' => 'n a'],
            ],
            'search' => route('platform.search'),
            'announcements' => collect(),
            'support' => null,
            'grace' => null,
        ];
    }
}
