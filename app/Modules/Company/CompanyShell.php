<?php

namespace App\Modules\Company;

use App\Modules\Billing\Enums\SubscriptionStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\Announcement;
use App\Modules\Platform\Models\SupportAccessGrant;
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
                fn ($items) => array_values(array_filter($items, fn ($item) => $can($item['can']) && ($open || $item['lapsed']))), $nav
            )),
            'actions' => array_values(array_filter([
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
