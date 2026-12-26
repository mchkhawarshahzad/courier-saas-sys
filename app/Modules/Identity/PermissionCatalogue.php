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
                'subscription.view' => ['label' => 'View subscription', 'description' => 'Plan, limits, usage, invoices and add-ons'],
                'subscription.manage' => ['label' => 'Manage subscription', 'description' => 'Change the plan, buy add-ons, pay and cancel. Spends money of the company'],
                'platform_support.use' => ['label' => 'Ask the platform', 'description' => 'Write to the support of the platform and read its answers'],
            ],
            'Shipments' => [
                'shipments.view' => ['label' => 'View shipments', 'description' => 'Search, open and print shipments of their branches'],
                'shipments.create' => ['label' => 'Book shipments', 'description' => 'Book from the panel or the branch counter'],
                'shipments.update' => ['label' => 'Edit shipments', 'description' => 'Correct contacts and delivery details, add files'],
                'shipments.price' => ['label' => 'Set prices', 'description' => 'Give discounts or type a freight price by hand'],
                'shipments.import' => ['label' => 'Import shipments', 'description' => 'Book many shipments from a CSV or Excel file'],
                'shipments.handle' => ['label' => 'Handle parcels', 'description' => 'Receive, sort, bag and dispatch'],
                'shipments.deliver' => ['label' => 'Record pickup and delivery', 'description' => 'Pickup, out for delivery, attempts and delivered'],
                'shipments.exceptions' => ['label' => 'Record problems', 'description' => 'On hold, return, damaged and lost'],
                'shipments.cancel' => ['label' => 'Cancel shipments', 'description' => 'Cancel before the parcel is on its way'],
                'shipments.correct' => ['label' => 'Correct a final status', 'description' => 'Reopen a delivered, returned, cancelled or lost shipment'],
            ],
            'Network' => [
                'branches.view' => ['label' => 'View branches', 'description' => 'Branch details and the parcels in each'],
                'branches.manage' => ['label' => 'Manage branches', 'description' => 'Create, edit and close branches'],
                'all_branches.view' => ['label' => 'See every branch', 'description' => 'Without this, a person sees only the branches they are assigned to'],
                'merchants.view' => ['label' => 'View merchants', 'description' => 'Merchant accounts and contacts'],
                'merchants.manage' => ['label' => 'Manage merchants', 'description' => 'Add and edit merchant accounts'],
                'merchants.approve' => ['label' => 'Decide on merchants', 'description' => 'Approve, reject and suspend merchant accounts'],
                'operations.view' => ['label' => 'View services', 'description' => 'Services, statuses and number formats'],
                'operations.manage' => ['label' => 'Manage services', 'description' => 'Change services, statuses and number formats'],
            ],
            'Dispatch' => [
                'dispatch.view' => ['label' => 'View dispatch', 'description' => 'Runs, stops and the live map of their branches'],
                'dispatch.manage' => ['label' => 'Dispatch', 'description' => 'Assign work, change runs and record results for a rider'],
                'riders.view' => ['label' => 'View riders', 'description' => 'Riders, shifts, attendance and vehicles'],
                'riders.manage' => ['label' => 'Manage riders', 'description' => 'Add riders and vehicles, plan shifts'],
            ],
            'Hub' => [
                'hub.view' => ['label' => 'View hub work', 'description' => 'Bags, manifests and trips. Handling them needs "Handle parcels"'],
                'hub.settle' => ['label' => 'Settle differences', 'description' => 'Decide about missing, extra and damaged parcels'],
            ],
            'Returns' => [
                'returns.view' => ['label' => 'View returns', 'description' => 'Return requests, stock and history'],
                'returns.create' => ['label' => 'Ask for returns', 'description' => 'Open a return, a reverse pickup or an exchange, and hand parcels back'],
                'returns.authorise' => ['label' => 'Authorise returns', 'description' => 'Approve or decline returns and set their charge'],
            ],
            'Prices' => [
                'pricing.view' => ['label' => 'View prices', 'description' => 'Price lists, areas, taxes, promotions and the calculator'],
                'pricing.manage' => ['label' => 'Prepare prices', 'description' => 'Edit drafts of price lists, areas and contracts'],
                'pricing.publish' => ['label' => 'Publish prices', 'description' => 'Put a price list in force, set taxes, promotions and exchange rates'],
            ],
            'Cash' => [
                'cash.view' => ['label' => 'View cash', 'description' => 'Cash of riders and branches, and what is on the way'],
                'cash.handle' => ['label' => 'Handle cash', 'description' => 'Receive and count cash from riders, send it to another branch or the bank'],
                'cash.settle' => ['label' => 'Decide on cash differences', 'description' => 'Charge a shortage to the rider or write it off'],
                'payments.record' => ['label' => 'Record payments', 'description' => 'Take payments from merchants and pay out of the till'],
            ],
            'Finance' => [
                'invoices.view' => ['label' => 'View invoices', 'description' => 'Invoices, credit notes, payments and merchant accounts'],
                'invoices.manage' => ['label' => 'Manage invoices', 'description' => 'Issue invoices, credit and debit notes, set credit limits'],
                'settlements.view' => ['label' => 'View settlements', 'description' => 'What is owed to merchants, settlements and payouts'],
                'settlements.prepare' => ['label' => 'Prepare settlements', 'description' => 'Put collected cash and deductions together for a merchant'],
                'settlements.approve' => ['label' => 'Approve settlements', 'description' => 'Approve what someone else prepared, and check bank accounts'],
                'settlements.pay' => ['label' => 'Pay out', 'description' => 'Send approved settlements to the bank and record the result'],
                'finance.view' => ['label' => 'View accounts', 'description' => 'Chart of accounts, journal, expenses and financial reports'],
                'finance.post' => ['label' => 'Post entries', 'description' => 'Record expenses, supplier bills and manual entries, and reverse them'],
                'finance.close' => ['label' => 'Close periods', 'description' => 'Set up accounts and stop postings before a day'],
            ],
            'Partners' => [
                'partners.view' => ['label' => 'View franchises and partners', 'description' => 'Agreements, commissions and statements. Without "See every branch", only a franchise whose branches they all see'],
                'partners.manage' => ['label' => 'Manage franchises and partners', 'description' => 'Add partners, their branches, agreements and commission rules'],
                'partners.settle' => ['label' => 'Prepare partner statements', 'description' => 'Put commissions together for payment. Approving and paying need the rights for settlements'],
            ],
            'Website' => [
                'website.view' => ['label' => 'View the website panel', 'description' => 'Pages, menus, banners and settings of the website'],
                'website.manage' => ['label' => 'Edit the website', 'description' => 'Pages, menus, banners, languages and settings'],
                'domains.manage' => ['label' => 'Manage domains', 'description' => 'Connect the company\'s own domain'],
            ],
            'Notifications' => [
                'notifications.view' => ['label' => 'View notifications', 'description' => 'What is sent to whom, and what became of it'],
                'notifications.manage' => ['label' => 'Set up notifications', 'description' => 'Events, texts, and accounts for email, SMS and WhatsApp'],
            ],
            'Support' => [
                'tickets.view' => ['label' => 'View tickets', 'description' => 'Questions, complaints and claims. Without "See every branch", only those about their branches or given to them'],
                'tickets.answer' => ['label' => 'Answer tickets', 'description' => 'Open tickets, answer, write notes, give them to colleagues and set priorities'],
                'tickets.manage' => ['label' => 'Set support rules', 'description' => 'Working hours, due times, who is told about late tickets, and the liability for claims'],
                'claims.decide' => ['label' => 'Decide claims', 'description' => 'Accept or decline compensation, up to the liability of the company'],
                'claims.exceed' => ['label' => 'Exceed the liability', 'description' => 'Accept more than the company is liable for'],
                'claims.pay' => ['label' => 'Pay claims', 'description' => 'Pay accepted claims, and take a payment back'],
            ],
            'Carriers' => [
                'carriers.view' => ['label' => 'View carriers', 'description' => 'Accounts at other carriers and the parcels they have'],
                'carriers.handover' => ['label' => 'Hand parcels to carriers', 'description' => 'Compare prices, book, print their labels, order pickups and record what they report'],
                'carriers.invoices' => ['label' => 'Check carrier invoices', 'description' => 'Compare what carriers charge with what was agreed, and accept it for payment'],
                'carriers.manage' => ['label' => 'Manage carriers', 'description' => 'Add accounts at other carriers and switch them on'],
            ],
            'Reports' => [
                'reports.view' => ['label' => 'View reports', 'description' => 'Open reports for their branches'],
                'reports.export' => ['label' => 'Export reports', 'description' => 'Download reports as CSV, Excel or PDF'],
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
                'privacy.manage' => ['label' => 'Manage security and privacy', 'description' => 'Two-factor sign-in for all, how long records are kept, and requests of people for their data'],
                'support_access.view' => ['label' => 'View support access', 'description' => 'See requests from platform support'],
                'support_access.manage' => ['label' => 'Decide support access', 'description' => 'Approve, deny and revoke support sessions'],
            ],
        ];
    }

    /**
     * What accounts of a merchant can do, always within that merchant. These never
     * mix with the permissions of staff.
     *
     * @return array<string, array<string, array{label: string, description: string}>>
     */
    public static function portalModules(): array
    {
        return ['Merchant portal' => [
            'portal.shipments' => ['label' => 'View shipments', 'description' => 'Search and open shipments, print labels'],
            'portal.book' => ['label' => 'Book shipments', 'description' => 'One at a time, in bulk or from a file'],
            'portal.requests' => ['label' => 'Send requests', 'description' => 'Ask for a pickup, a cancellation or a return'],
            'portal.addresses' => ['label' => 'Manage addresses', 'description' => 'Stores, warehouses, pickup addresses and recipients'],
            'portal.finance' => ['label' => 'View money', 'description' => 'Collected cash, settlements, invoices, prices and bank details'],
            'portal.reports' => ['label' => 'Use reports', 'description' => 'Open and download reports'],
            'portal.profile' => ['label' => 'Manage the business', 'description' => 'Company details and verification documents'],
            'portal.support' => ['label' => 'Ask support', 'description' => 'Open tickets, read all tickets of the business and ask for compensation'],
            'portal.shops' => ['label' => 'Connect shops', 'description' => 'Bring in orders of web shops and book them'],
            'portal.api' => ['label' => 'Manage the API', 'description' => 'Keys for programs that book and track'],
            'portal.team' => ['label' => 'Manage the team', 'description' => 'Invite colleagues and choose their role'],
        ]];
    }

    /**
     * What a rider may be given. Always limited to work assigned to that rider.
     *
     * @return array<string, array<string, array{label: string, description: string}>>
     */
    public static function riderModules(): array
    {
        return ['Rider' => [
            'rider.pickups' => ['label' => 'Collect parcels', 'description' => 'Pickups from senders'],
            'rider.deliveries' => ['label' => 'Deliver parcels', 'description' => 'Deliveries to receivers and returns to senders'],
        ]];
    }

    /** @return list<string> */
    public static function riderKeys(): array
    {
        return array_keys(self::riderModules()['Rider']);
    }

    /** @return list<string> */
    public static function portalKeys(): array
    {
        return array_merge(...array_map('array_keys', array_values(self::portalModules())));
    }

    public static function label(string $key): string
    {
        foreach ([...self::modules(), ...self::portalModules(), ...self::riderModules()] as $permissions) {
            if (isset($permissions[$key])) {
                return $permissions[$key]['label'];
            }
        }

        return $key;
    }

    /** @return list<string> permissions of staff */
    public static function keys(): array
    {
        return array_merge(...array_map('array_keys', array_values(self::modules())));
    }

    public static function has(string $key): bool
    {
        return in_array($key, self::keys(), true) || in_array($key, self::portalKeys(), true) || in_array($key, self::riderKeys(), true);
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
        return ['subscription.manage', 'privacy.manage', 'users.create', 'users.update', 'users.deactivate', 'roles.manage', 'support_access.manage'];
    }

    /**
     * Default roles for every company. "*" is every permission, now and later.
     *
     * @return array<string, array{name: string, audience: string, description: string, permissions: list<string>}>
     */
    public static function defaultRoles(): array
    {
        $team = ['users.view', 'roles.view'];
        $everywhere = ['all_branches.view'];
        $look = ['shipments.view', 'branches.view'];
        $desk = [...$look, 'shipments.create', 'shipments.update', 'merchants.view'];
        $floor = [...$look, 'shipments.handle', 'shipments.exceptions', 'hub.view', 'returns.view'];
        $dispatch = ['dispatch.view', 'dispatch.manage', 'riders.view'];
        $branch = [...$desk, 'shipments.import', 'shipments.price', 'shipments.handle', 'shipments.deliver', 'shipments.exceptions', 'shipments.cancel', 'merchants.manage', 'operations.view', 'reports.view', 'reports.export', ...$dispatch, 'riders.manage', 'hub.view', 'hub.settle', 'returns.view', 'returns.create', 'returns.authorise', 'pricing.view', 'cash.view', 'cash.handle', 'payments.record', 'invoices.view', 'carriers.view', 'carriers.handover', 'tickets.view', 'tickets.answer'];
        $money = ['tickets.view', 'claims.pay', 'carriers.view', 'carriers.invoices', 'partners.view', 'partners.settle', ...array_keys(self::modules()['Prices']), ...array_keys(self::modules()['Cash']), ...array_keys(self::modules()['Finance'])];
        $shipping = [...array_keys(self::modules()['Shipments']), ...array_keys(self::modules()['Network']), ...array_keys(self::modules()['Dispatch']), ...array_keys(self::modules()['Hub']), ...array_keys(self::modules()['Returns']), ...array_keys(self::modules()['Reports'])];
        $role = fn (string $name, string $description, array $permissions = [], string $audience = 'staff') => compact('name', 'audience', 'description', 'permissions');

        return [
            'owner' => $role('Company owner', 'Full control of the company, including its subscription', ['*']),
            'administrator' => $role('Company administrator', 'Runs the system day to day', [
                ...$shipping, ...$money, 'partners.manage', ...array_keys(self::modules()['Website']), ...array_keys(self::modules()['Notifications']), ...array_keys(self::modules()['Carriers']), ...array_keys(self::modules()['Support']), 'settings.view', 'settings.update', 'subscription.view', 'platform_support.use', 'users.view', 'users.create', 'users.update',
                'users.deactivate', 'roles.view', 'roles.manage', 'audit.view', 'privacy.manage', 'support_access.view',
            ]),
            'operations_manager' => $role('Operations manager', 'Oversees shipments across all branches', [...$shipping, 'partners.view', 'carriers.view', 'carriers.handover', 'tickets.view', 'tickets.answer', 'tickets.manage', 'claims.decide', 'pricing.view', 'cash.view', 'settings.view', ...$team]),
            'regional_manager' => $role('Regional manager', 'Oversees the branches of one region', [...$branch, ...$team]),
            'branch_manager' => $role('Branch manager', 'Runs one branch and its staff', [...$branch, ...$team]),
            'booking_officer' => $role('Booking officer', 'Books shipments at the counter', $desk),
            'warehouse_officer' => $role('Warehouse officer', 'Receives and stores parcels', $floor),
            'sorting_officer' => $role('Sorting officer', 'Sorts and bags parcels', $floor),
            'dispatch_officer' => $role('Dispatch officer', 'Assigns riders and dispatches vehicles', [...$floor, 'shipments.deliver', ...$dispatch, 'returns.create', 'carriers.view', 'carriers.handover']),
            'finance_manager' => $role('Finance manager', 'Approves settlements and closes periods', ['settings.view', 'subscription.view', 'audit.view', ...$everywhere, ...$look, ...$money, 'merchants.view', 'operations.view', 'reports.view', 'reports.export']),
            'accountant' => $role('Accountant', 'Posts entries, invoices and settlements', ['subscription.view', ...$everywhere, ...$look, ...array_values(array_diff($money, ['pricing.publish', 'settlements.approve', 'finance.close', 'cash.settle'])), 'merchants.view', 'operations.view', 'reports.view', 'reports.export']),
            'cashier' => $role('Cashier', 'Receives and counts cash', [...$look, 'cash.view', 'cash.handle', 'payments.record', 'invoices.view', 'merchants.view', 'reports.view']),
            'franchise_owner' => $role('Franchise owner', 'Runs a franchise office', [...$branch, 'partners.view']),
            'pickup_rider' => $role('Pickup rider', 'Collects parcels from senders', ['rider.pickups'], 'rider'),
            'delivery_rider' => $role('Delivery rider', 'Delivers parcels and collects cash', ['rider.deliveries'], 'rider'),
            'support_agent' => $role('Customer support agent', 'Answers customers and handles claims', [...$everywhere, ...$look, 'merchants.view', 'shipments.update', 'tickets.view', 'tickets.answer', 'notifications.view', 'dispatch.view', 'returns.view', 'returns.create', 'pricing.view', 'invoices.view', 'settlements.view']),
            'auditor' => $role('Auditor', 'Reads everything, changes nothing', array_values(array_filter(self::keys(), self::isReadOnly(...)))),
            'merchant_admin' => $role('Merchant administrator', 'Manages a merchant account', self::portalKeys(), 'merchant'),
            'merchant_employee' => $role('Merchant employee', 'Books and tracks for a merchant', ['portal.shipments', 'portal.book', 'portal.requests', 'portal.addresses', 'portal.support'], 'merchant'),
        ];
    }
}
