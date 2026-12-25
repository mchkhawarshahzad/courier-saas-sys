<?php

namespace App\Modules\Platform;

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
                    ['label' => 'Plans', 'route' => 'platform.plans.index', 'match' => 'platform.plans.*', 'icon' => 'layers'],
                ],
                'Operations' => [
                    ['label' => 'Support access', 'route' => 'platform.support.index', 'icon' => 'life-preserver'],
                    ['label' => 'Announcements', 'route' => 'platform.announcements.index', 'match' => 'platform.announcements.*', 'icon' => 'megaphone'],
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
