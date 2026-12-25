<?php

namespace App\Modules\Identity;

/**
 * Permissions the code checks, and the default roles built from them. Later
 * phases add their permissions here together with the screens that check them.
 */
class PermissionCatalogue
{
    /** @return array<string, array<string, array{label: string, description: string}>> module => key => details */
    public static function modules(): array
    {
        return [
            'Company' => [
                'settings.view' => ['label' => 'View company settings', 'description' => 'Profile, branding and regional settings'],
                'settings.update' => ['label' => 'Change company settings', 'description' => 'Edit profile, branding and regional settings'],
                'subscription.view' => ['label' => 'View subscription', 'description' => 'Plan, limits, usage and billing history'],
            ],
            'Team' => [
                'users.view' => ['label' => 'View staff', 'description' => 'See staff accounts and their roles'],
                'users.create' => ['label' => 'Invite staff', 'description' => 'Create accounts and send invitations'],
                'users.update' => ['label' => 'Edit staff', 'description' => 'Change details and assign roles'],
                'users.deactivate' => ['label' => 'Deactivate staff', 'description' => 'Block or restore an account'],
                'roles.view' => ['label' => 'View roles', 'description' => 'See roles and what they allow'],
                'roles.manage' => ['label' => 'Manage roles', 'description' => 'Create, edit and delete roles'],
            ],
            'Security' => [
                'audit.view' => ['label' => 'View audit log', 'description' => 'See who changed what, and when'],
                'support_access.view' => ['label' => 'View support access', 'description' => 'See requests from platform support'],
                'support_access.manage' => ['label' => 'Decide support access', 'description' => 'Approve, deny and revoke support sessions'],
            ],
        ];
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_merge(...array_map('array_keys', array_values(self::modules())));
    }

    public static function has(string $key): bool
    {
        return in_array($key, self::keys(), true);
    }

    public static function isReadOnly(string $key): bool
    {
        return str_ends_with($key, '.view');
    }

    /**
     * What full support access never includes: creating accounts, changing
     * rights, or approving its own access.
     *
     * @return list<string>
     */
    public static function withheldFromSupport(): array
    {
        return ['users.create', 'users.update', 'users.deactivate', 'roles.manage', 'support_access.manage'];
    }

    /**
     * Default roles for every company. "*" is every permission, now and later.
     *
     * @return array<string, array{name: string, audience: string, description: string, permissions: list<string>}>
     */
    public static function defaultRoles(): array
    {
        $team = ['users.view', 'roles.view'];
        $role = fn (string $name, string $description, array $permissions = [], string $audience = 'staff') => compact('name', 'audience', 'description', 'permissions');

        return [
            'owner' => $role('Company owner', 'Full control of the company, including its subscription', ['*']),
            'administrator' => $role('Company administrator', 'Runs the system day to day', [
                'settings.view', 'settings.update', 'subscription.view', 'users.view', 'users.create', 'users.update',
                'users.deactivate', 'roles.view', 'roles.manage', 'audit.view', 'support_access.view',
            ]),
            'operations_manager' => $role('Operations manager', 'Oversees shipments across all branches', ['settings.view', ...$team]),
            'regional_manager' => $role('Regional manager', 'Oversees the branches of one region', $team),
            'branch_manager' => $role('Branch manager', 'Runs one branch and its staff', $team),
            'booking_officer' => $role('Booking officer', 'Books shipments at the counter'),
            'warehouse_officer' => $role('Warehouse officer', 'Receives and stores parcels'),
            'sorting_officer' => $role('Sorting officer', 'Sorts and bags parcels'),
            'dispatch_officer' => $role('Dispatch officer', 'Assigns riders and dispatches vehicles'),
            'finance_manager' => $role('Finance manager', 'Approves settlements and closes periods', ['settings.view', 'subscription.view', 'audit.view']),
            'accountant' => $role('Accountant', 'Posts entries, invoices and settlements', ['subscription.view']),
            'cashier' => $role('Cashier', 'Receives and counts cash'),
            'franchise_owner' => $role('Franchise owner', 'Runs a franchise office'),
            'pickup_rider' => $role('Pickup rider', 'Collects parcels from senders'),
            'delivery_rider' => $role('Delivery rider', 'Delivers parcels and collects cash'),
            'support_agent' => $role('Customer support agent', 'Answers customers and handles claims'),
            'auditor' => $role('Auditor', 'Reads everything, changes nothing', array_values(array_filter(self::keys(), self::isReadOnly(...)))),
            'merchant_admin' => $role('Merchant administrator', 'Manages a merchant account', [], 'merchant'),
            'merchant_employee' => $role('Merchant employee', 'Books and tracks for a merchant', [], 'merchant'),
        ];
    }
}
