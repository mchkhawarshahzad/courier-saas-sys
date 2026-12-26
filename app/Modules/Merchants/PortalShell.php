<?php

namespace App\Modules\Merchants;

use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Enums\MerchantStatus;
use App\Modules\Messaging\Http\InboxController;
use Illuminate\Support\Facades\Auth;

/** What surrounds every page of the merchant portal. */
class PortalShell
{
    /** @return array<string, mixed> */
    public function data(): array
    {
        /** @var User $user */
        $user = Auth::guard('web')->user();
        $active = $user->merchant->status === MerchantStatus::Active;
        $item = fn (string $label, string $route, string $icon, ?string $can, ?string $match = null, bool $needsActive = false) => compact('label', 'route', 'icon', 'can', 'needsActive') + ['match' => $match ?? $route];

        $unread = InboxController::unread($user);
        $nav = [
            '' => [$item('Overview', 'tenant.portal.dashboard', 'speedometer2', null), $item('Messages', 'tenant.portal.messages.index', 'bell', null, 'tenant.portal.messages.*') + ['count' => $unread]],
            'Shipments' => [
                $item('Shipments', 'tenant.portal.shipments.index', 'box-seam', 'portal.shipments', 'tenant.portal.shipments.*'),
                $item('Book a shipment', 'tenant.portal.book', 'plus-square', 'portal.book', null, true),
                $item('Book many', 'tenant.portal.bulk', 'table', 'portal.book', null, true),
                $item('Import a file', 'tenant.portal.imports.index', 'file-earmark-arrow-up', 'portal.book', 'tenant.portal.imports.*', true),
                $item('Shops', 'tenant.portal.shops.index', 'cart3', 'portal.shops', 'tenant.portal.shops.*', true),
                $item('Requests', 'tenant.portal.requests.index', 'arrow-left-right', 'portal.requests', 'tenant.portal.requests.*'),
                $item('Returns', 'tenant.portal.returns.index', 'arrow-counterclockwise', 'portal.shipments'),
                $item('Support', 'tenant.portal.support.index', 'chat-left-text', 'portal.support', 'tenant.portal.support.*'),
                $item('Reports', 'tenant.portal.reports.index', 'bar-chart', 'portal.reports', 'tenant.portal.reports.*'),
            ],
            'Addresses' => [
                $item('Stores and pickup points', 'tenant.portal.places.index', 'shop', 'portal.addresses', 'tenant.portal.places.*'),
                $item('Address book', 'tenant.portal.recipients.index', 'person-rolodex', 'portal.addresses', 'tenant.portal.recipients.*'),
            ],
            'Money' => [
                $item('Balance', 'tenant.portal.money', 'wallet2', 'portal.finance'),
                $item('Settlements', 'tenant.portal.settlements.index', 'arrow-repeat', 'portal.finance', 'tenant.portal.settlements.*'),
                $item('Invoices', 'tenant.portal.invoices.index', 'receipt', 'portal.finance', 'tenant.portal.invoices.*'),
                $item('Prices', 'tenant.portal.prices', 'tags', 'portal.finance'),
                $item('Bank details', 'tenant.portal.banks', 'bank', 'portal.finance'),
            ],
            'Business' => [
                $item('Company profile', 'tenant.portal.business', 'building', 'portal.profile'),
                $item('API and webhooks', 'tenant.portal.api.index', 'braces', 'portal.api', 'tenant.portal.api.*'),
                $item('Team', 'tenant.portal.team.index', 'people', 'portal.team', 'tenant.portal.team.*'),
            ],
        ];

        return [
            'area' => 'tenant.portal', 'user' => $user, 'subtitle' => $user->merchant->business_name,
            'nav' => array_filter(array_map(fn ($items) => array_values(array_filter($items, fn ($i) => ($i['can'] === null || $user->hasPermission($i['can'])) && ($active || ! $i['needsActive']))), $nav)),
            'actions' => $active && $user->hasPermission('portal.book') ? [
                ['label' => 'Book a shipment', 'url' => route('tenant.portal.book'), 'icon' => 'box-seam', 'key' => 'n b'],
                ['label' => 'Book many', 'url' => route('tenant.portal.bulk'), 'icon' => 'table', 'key' => 'n m'],
            ] : [],
            'search' => $user->hasPermission('portal.shipments') ? route('tenant.portal.search') : null,
            'announcements' => collect(), 'support' => null, 'grace' => null,
        ];
    }
}
