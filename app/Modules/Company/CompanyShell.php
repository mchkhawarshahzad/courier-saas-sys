<?php

namespace App\Modules\Company;

use App\Modules\Billing\Enums\SubscriptionStatus;
use App\Modules\Finance\Models\CashTransfer;
use App\Modules\Finance\Models\Settlement;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Models\ShipmentRequest;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerStatement;
use App\Modules\Platform\Models\Announcement;
use App\Modules\Platform\Models\SupportAccessGrant;
use App\Modules\Returns\Models\ShipmentReturn;
use App\Modules\RiderApp\Models\RiderAction;
use App\Modules\Shipments\Models\ShipmentStatus;
use App\Modules\Support\Models\Claim;
use App\Modules\Support\Models\Ticket;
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
                ['label' => 'All shipments', 'route' => 'tenant.shipments.index', 'match' => ['tenant.shipments.index', 'tenant.shipments.show', 'tenant.shipments.edit', 'tenant.shipments.hand-over'], 'icon' => 'box-seam', 'can' => 'shipments.view', 'lapsed' => false],
                ['label' => 'Book a shipment', 'route' => 'tenant.shipments.create', 'icon' => 'plus-square', 'can' => 'shipments.create', 'lapsed' => false],
                ['label' => 'Branch counter', 'route' => 'tenant.shipments.counter', 'icon' => 'shop-window', 'can' => 'shipments.create', 'lapsed' => false],
                ['label' => 'Update many', 'route' => 'tenant.shipments.many', 'icon' => 'upc-scan', 'can' => 'shipments.view', 'any' => ShipmentStatus::PERMISSIONS, 'lapsed' => false],
                ['label' => 'Import', 'route' => 'tenant.imports.index', 'match' => 'tenant.imports.*', 'icon' => 'file-earmark-arrow-up', 'can' => 'shipments.import', 'lapsed' => false],
                ['label' => 'Reports', 'route' => 'tenant.reports.index', 'match' => 'tenant.reports.*', 'icon' => 'bar-chart', 'can' => 'reports.view', 'lapsed' => false],
            ],
            'Dispatch' => [
                ['label' => 'Dispatch board', 'route' => 'tenant.dispatch', 'match' => ['tenant.dispatch', 'tenant.dispatch.settings', 'tenant.dispatch.zones.*'], 'icon' => 'signpost-split', 'can' => 'dispatch.view', 'lapsed' => false],
                ['label' => 'Runs', 'route' => 'tenant.runs.index', 'match' => ['tenant.runs.*', 'tenant.stops.*'], 'icon' => 'list-check', 'can' => 'dispatch.view', 'lapsed' => false],
                ['label' => 'Live map', 'route' => 'tenant.dispatch.map', 'icon' => 'geo-alt', 'can' => 'dispatch.view', 'lapsed' => false],
                ['label' => 'App messages', 'route' => 'tenant.app-messages.index', 'match' => 'tenant.app-messages.*', 'icon' => 'phone', 'can' => 'dispatch.view', 'lapsed' => false,
                    'count' => $can('dispatch.manage') ? RiderAction::query()->visibleTo($user)->where('status', 'refused')->count() : 0],
                ['label' => 'Riders', 'route' => 'tenant.riders.index', 'match' => 'tenant.riders.*', 'icon' => 'bicycle', 'can' => 'riders.view', 'lapsed' => false],
                ['label' => 'Vehicles', 'route' => 'tenant.vehicles.index', 'icon' => 'truck', 'can' => 'riders.view', 'lapsed' => false],
            ],
            'Hub' => [
                ['label' => 'Scan in', 'route' => 'tenant.hub.desk', 'icon' => 'box-arrow-in-down', 'can' => 'shipments.handle', 'lapsed' => false],
                ['label' => 'Bags', 'route' => 'tenant.hub.bags.index', 'match' => 'tenant.hub.bags.*', 'icon' => 'bag', 'can' => 'hub.view', 'lapsed' => false],
                ['label' => 'Manifests', 'route' => 'tenant.hub.manifests.index', 'match' => 'tenant.hub.manifests.*', 'icon' => 'card-checklist', 'can' => 'hub.view', 'lapsed' => false],
                ['label' => 'Trips', 'route' => 'tenant.hub.trips.index', 'match' => 'tenant.hub.trips.*', 'icon' => 'truck-front', 'can' => 'hub.view', 'lapsed' => false],
                ['label' => 'Returns', 'route' => 'tenant.returns.index', 'match' => 'tenant.returns.*', 'icon' => 'arrow-counterclockwise', 'can' => 'returns.view', 'lapsed' => false,
                    'count' => $can('returns.authorise') ? ShipmentReturn::query()->visibleTo($user)->where('status', 'requested')->count() : 0],
            ],
            'Support' => [
                ['label' => 'Promises', 'route' => 'tenant.sla.index', 'match' => 'tenant.sla.*', 'icon' => 'stopwatch', 'can' => 'shipments.view', 'lapsed' => false],
                ['label' => 'Tickets', 'route' => 'tenant.support.index', 'match' => 'tenant.support.*', 'icon' => 'chat-left-text', 'can' => 'tickets.view', 'lapsed' => false,
                    'count' => $can('tickets.answer') ? Ticket::query()->visibleTo($user)->where('state', 'open')->where(fn ($q) => $q->whereNull('assignee_id')->orWhere('assignee_id', $user->id))->count() : 0],
                ['label' => 'Claims', 'route' => 'tenant.claims.index', 'icon' => 'shield-exclamation', 'can' => 'tickets.view', 'lapsed' => false,
                    'count' => $can('claims.decide') ? Claim::query()->where('state', 'submitted')->whereHas('ticket', fn ($q) => $q->visibleTo($user))->count() : 0],
            ],
            'Network' => [
                ['label' => 'Merchant requests', 'route' => 'tenant.requests.index', 'icon' => 'arrow-left-right', 'can' => 'shipments.view', 'any' => array_column(ShipmentRequest::KINDS, 1), 'lapsed' => false,
                    'count' => $this->requests($user)],
                ['label' => 'Branches', 'route' => 'tenant.branches.index', 'match' => 'tenant.branches.*', 'icon' => 'building', 'can' => 'branches.view', 'lapsed' => false],
                ['label' => 'Partners', 'route' => 'tenant.partners.index', 'match' => 'tenant.partners.*', 'icon' => 'diagram-3', 'can' => 'partners.view', 'lapsed' => false,
                    'count' => $can('settlements.approve') && $can('partners.view') ? PartnerStatement::query()->where('status', 'prepared')->where('prepared_by', '!=', $user->id)->whereIn('partner_id', Partner::query()->visibleTo($user)->select('id'))->count() : 0],
                ['label' => 'Merchants', 'route' => 'tenant.merchants.index', 'match' => 'tenant.merchants.*', 'icon' => 'shop', 'can' => 'merchants.view', 'lapsed' => false,
                    'count' => $can('merchants.approve') ? Merchant::query()->visibleTo($user)->where('status', 'pending')->count() : 0],
                ['label' => 'Services', 'route' => 'tenant.operations.services', 'match' => 'tenant.operations.*', 'icon' => 'sliders', 'can' => 'operations.view', 'lapsed' => false],
            ],
            'Finance' => [
                ['label' => 'Cash desk', 'route' => 'tenant.cash.index', 'match' => 'tenant.cash.*', 'icon' => 'cash-coin', 'can' => 'cash.view', 'lapsed' => false,
                    'count' => $can('cash.handle') ? CashTransfer::query()->visibleTo($user)->where('status', 'sent')->where('kind', 'handover')->count() : 0],
                ['label' => 'Settlements', 'route' => 'tenant.settlements.index', 'match' => ['tenant.settlements.*', 'tenant.payouts.*'], 'icon' => 'arrow-repeat', 'can' => 'settlements.view', 'lapsed' => false,
                    'count' => $can('settlements.approve') ? Settlement::query()->visibleTo($user)->where('status', 'prepared')->where('prepared_by', '!=', $user->id)->count() : 0],
                ['label' => 'Invoices', 'route' => 'tenant.invoices.index', 'match' => 'tenant.invoices.*', 'icon' => 'receipt', 'can' => 'invoices.view', 'lapsed' => false],
                ['label' => 'Accounts', 'route' => 'tenant.books.index', 'match' => 'tenant.books.*', 'icon' => 'journal-bookmark', 'can' => 'finance.view', 'lapsed' => false],
                ['label' => 'Prices', 'route' => 'tenant.prices.index', 'match' => 'tenant.prices.*', 'icon' => 'tags', 'can' => 'pricing.view', 'lapsed' => false],
            ],
            'Website' => [
                ['label' => 'Website', 'route' => 'tenant.website.pages.index', 'match' => ['tenant.website.pages.*', 'tenant.website.menus', 'tenant.website.lists.*', 'tenant.website.media.*', 'tenant.website.settings', 'tenant.website.domains.*'], 'icon' => 'window', 'can' => 'website.view', 'lapsed' => false],
            ],
            'Notifications' => [
                ['label' => 'Notifications', 'route' => 'tenant.notifications.index', 'match' => 'tenant.notifications.*', 'icon' => 'bell', 'can' => 'notifications.view', 'lapsed' => false],
            ],
            'Carriers' => [
                ['label' => 'Carriers', 'route' => 'tenant.carriers.parcels', 'match' => 'tenant.carriers.*', 'icon' => 'airplane', 'can' => 'carriers.view', 'lapsed' => false],
            ],
            'Team' => [
                ['label' => 'Staff', 'route' => 'tenant.staff.index', 'match' => 'tenant.staff.*', 'icon' => 'people', 'can' => 'users.view', 'lapsed' => false],
                ['label' => 'Roles', 'route' => 'tenant.roles.index', 'match' => 'tenant.roles.*', 'icon' => 'person-badge', 'can' => 'roles.view', 'lapsed' => false],
            ],
            'Company' => [
                ['label' => 'Settings', 'route' => 'tenant.settings', 'icon' => 'gear', 'can' => 'settings.view', 'lapsed' => false],
                ['label' => 'Security and privacy', 'route' => 'tenant.privacy', 'match' => 'tenant.privacy*', 'icon' => 'shield-lock', 'can' => 'privacy.manage', 'lapsed' => false],
                ['label' => 'Subscription', 'route' => 'tenant.subscription', 'match' => 'tenant.subscription*', 'icon' => 'credit-card', 'can' => 'subscription.view', 'lapsed' => true],
                ['label' => 'Ask the platform', 'route' => 'tenant.platform-support.index', 'match' => 'tenant.platform-support.*', 'icon' => 'chat-left-text', 'can' => 'platform_support.use', 'lapsed' => true],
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
                $open && $can('dispatch.view') ? ['label' => 'Dispatch board', 'url' => route('tenant.dispatch'), 'icon' => 'signpost-split', 'key' => 'g d'] : null,
                $open && $can('cash.view') ? ['label' => 'Cash desk', 'url' => route('tenant.cash.index'), 'icon' => 'cash-coin', 'key' => 'g k'] : null,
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

    /** Open requests this person can answer. */
    private function requests(User $user): int
    {
        $kinds = array_keys(array_filter(ShipmentRequest::KINDS, fn ($kind) => $user->hasPermission($kind[1])));

        return $kinds === [] ? 0 : ShipmentRequest::query()->visibleTo($user)->where('status', 'open')->whereIn('kind', $kinds)->count();
    }
}
