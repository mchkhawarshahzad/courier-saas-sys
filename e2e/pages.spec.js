import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import { admin, central, company, states } from './support.js';

const owner = company('karakoram');
const pages = {
    guest: [central + '/', central + '/signup', admin + '/login', admin + '/forgot-password', owner + '/app/login', owner + '/app/set-password/gone', company('volta') + '/app/login', owner + '/track', owner + '/track?n=TRK0000000000',
        ...['/', '/about', '/services', '/book', '/rates', '/rates?from_city=Lahore&to_city=Karachi&weight=2', '/domestic-shipping', '/international-shipping', '/cash-on-delivery', '/ecommerce-shipping', '/branches', '/contact', '/faq', '/support', '/terms', '/privacy', '/prohibited-items', '/merchants', '/customer-login', '/merchant-login', '/merchant/login', '/account/login', '/developers', '/ur', '/ur/track', '/ur/rates?weight=2', '/ur/book'].map((path) => owner + path),
        company('delta-parcel') + '/ar', company('delta-parcel') + '/ar/services', company('baltica') + '/'],
    admin: ['/', '/companies', 'a company', 'a pending company', '/companies/new', '/plans', '/plans/create', 'a plan', '/announcements', '/announcements/create', '/admins', '/support-access', '/audit', '/settings', '/profile',
        '/profile/two-factor', '/money', '/money/costs', '/invoices', '/invoices?status=open', 'a platform invoice', '/coupons', '/coupons/create', 'a coupon', '/addons', '/addons/create', 'an add-on', '/usage', '/tickets', 'a company ticket', '/system', '/system/faults', '/system/speed', '/system/jobs'],
    owner: ['/app', '/app/staff', '/app/staff/new', 'a colleague', '/app/roles', '/app/roles/new', 'a role', '/app/settings', '/app/settings/regional', '/app/settings/branding', '/app/subscription', '/app/audit', '/app/support-access', '/app/setup/profile', '/app/setup/branding', '/app/setup/team', '/app/setup/data', '/app/setup/sample', '/app/profile', '/app/profile/two-factor', '/app/subscription/plans', '/app/subscription/add-ons', '/app/subscription/invoices', 'our invoice', '/app/platform-support', 'our ticket', '/app/privacy', '/app/privacy/person?q=923001112223', '/app/merchants/import',
        '/app?days=365', '/app/shipments', '/app/shipments?group=failed&place=origin', '/app/shipments/new', '/app/counter', 'a delivered shipment', 'an open shipment', 'a shipment to edit', '/app/shipments/update-many',
        '/app/imports', '/app/branches', '/app/branches/new', 'a branch', 'a branch to edit', '/app/merchants', '/app/merchants/new', 'a merchant', 'a merchant to edit',
        '/app/operations/services', '/app/operations/services/new', 'a service', '/app/operations/numbers', '/app/operations/statuses', '/app/operations/statuses/new', 'a status',
        '/app/reports', '/app/reports/booking', '/app/reports/delivery', '/app/reports/undelivered', '/app/reports/ageing', '/app/reports/delayed', '/app/reports/lost-damaged', '/app/reports/branches', '/app/reports/merchants', 'public tracking',
        '/app/dispatch', '/app/dispatch?kind=pickup', '/app/dispatch?kind=return', '/app/dispatch/map', '/app/dispatch/settings', 'an area', '/app/runs', 'a run', '/app/riders', '/app/riders/new', 'a rider', 'a rider to edit', '/app/riders/attendance', 'the way of a rider', '/app/app-messages', '/app/vehicles',
        '/app/hub/receive', '/app/hub/bags', 'a bag', '/app/hub/manifests', 'a manifest', 'a closed manifest', '/app/hub/trips', 'a trip', '/app/returns', 'a completed return',
        '/app/reports/riders', '/app/reports/routes', '/app/reports/success', '/app/reports/hubs', '/app/reports/returns',
        '/app/prices', 'a price list', 'a price version', '/app/prices/areas', '/app/prices/areas/new', '/app/prices/taxes', '/app/prices/promotions', '/app/prices/currencies', '/app/prices/calculator',
        '/app/cash', '/app/cash/transfers', 'a cash transfer', '/app/settlements', '/app/settlements?view=open', '/app/settlements?view=done', 'a settlement', 'a new settlement', '/app/payouts', '/app/settlements/banks', '/app/invoices', 'an invoice', 'the account of a merchant',
        '/app/accounts', '/app/accounts/journal', 'a journal entry', '/app/accounts/new', '/app/accounts/expenses', '/app/accounts/banks', '/app/accounts/check',
        ...['cod-collection', 'cod-outstanding', 'cod-settlements', 'rider-cash', 'branch-cash', 'cash-book', 'revenue-branches', 'revenue-services', 'expenses', 'profit', 'invoices', 'tax', 'outstanding', 'trial-balance', 'financial-audit'].map((r) => `/app/reports/${r}`),
        '/app/carriers', '/app/carriers/invoices', 'a parcel with a carrier', '/app/partners', 'a franchise', '/app/reports/franchises', '/app/reports/sla', '/app/operations/customs', '/app/promises', '/app/promises?view=missed', '/app/promises/rules', '/app/promises/rules/new', 'a promise rule', '/app/dispatch?propose=1',
        '/app/notifications', 'the text of a message', '/app/notifications/channels', '/app/notifications/log', '/app/requests', '/app/requests?status=all', '/app/website/pages', 'a website page', '/app/website/banners', '/app/website/banners/new', '/app/website/testimonials', '/app/website/faqs', '/app/website/images', '/app/website/menus', '/app/website/settings', '/app/website/domains', '/app/support', 'a ticket', '/app/support/new', '/app/support/rules', '/app/claims'],
    rider: ['/rider', '/rider/cash', 'my run', 'my stop', '/rider/history', '/rider/profile', '/rider/profile/two-factor'],
    merchant: ['/merchant', '/merchant/money', '/merchant/settlements', 'my settlement', '/merchant/invoices', 'my invoice', '/merchant/prices', '/merchant/bank', '/merchant/returns', '/merchant/reports/returns', '/merchant/shipments', 'a merchant shipment', '/merchant/book', '/merchant/bulk', '/merchant/imports', '/merchant/requests', '/merchant/requests/new/pickup', '/merchant/recipients', '/merchant/recipients/new', '/merchant/places', '/merchant/places/new', '/merchant/team', '/merchant/business', '/merchant/shops', '/merchant/shops?add=opencart', 'my shop', 'an order', 'the settings of my shop', '/merchant/api', '/merchant/api/log', 'a webhook', '/merchant/messages', '/merchant/messages/settings', '/merchant/reports', '/merchant/reports/booking', '/merchant/profile', '/merchant/support', 'my ticket', '/merchant/support/new'],
    customer: ['/account', 'a customer shipment', '/account/support', '/account/support/new', '/book', '/account/places', '/account/recipients', '/account/recipients/new', '/account/messages', '/account/messages/settings', '/account/profile', '/account/profile/two-factor', '/account/data'],
};
/** Pages whose address contains an id: open the list and follow a link. */
const viaList = {
    'a company': ['/companies?q=karakoram', 'td a.main'],
    'a pending company': ['/companies?status=pending', 'td a.main'],
    'a plan': ['/plans', 'main a[href$="/edit"]'],
    'a platform invoice': ['/invoices', 'main td a[href*="/invoices/0"]'],
    'a coupon': ['/coupons', 'main a[href$="/edit"]'],
    'an add-on': ['/addons', 'main a[href$="/edit"]'],
    'a company ticket': ['/tickets', 'main a[href*="/tickets/0"]'],
    'our invoice': ['/app/subscription/invoices', 'main a[href*="/invoices/0"]'],
    'our ticket': ['/app/platform-support', 'main a[href*="/platform-support/0"]'],
    'a colleague': ['/app/staff?q=sara', 'main a[href*="/app/staff/0"]'],
    'a delivered shipment': ['/app/shipments?group=delivered', 'td a.main'],
    'an open shipment': ['/app/shipments?group=failed', 'td a.main'],
    'a shipment to edit': ['an open shipment', 'main a[href$="/edit"]'],
    'public tracking': ['a delivered shipment', 'main a[href*="/track?n="]'],
    'a branch': ['/app/branches', 'td a.main'],
    'a branch to edit': ['a branch', 'main a[href$="/edit"]'],
    'a merchant': ['/app/merchants', 'td a.main'],
    'a merchant to edit': ['a merchant', 'main a[href$="/edit"]'],
    'a service': ['/app/operations/services', 'td a.main'],
    'a status': ['/app/operations/statuses', 'td a.main'],
    'a website page': ['/app/website/pages', 'td a.main'],
    'a merchant shipment': ['/merchant/shipments', 'td a.main'],
    'a customer shipment': ['/account', 'main a[href*="/account/shipments/0"]'],
    'an area': ['/app/dispatch/settings', 'main a[href*="/zones/0"]'],
    'a run': ['/app/runs', 'td a.main'],
    'a rider': ['/app/riders', 'td a.main'],
    'the way of a rider': ['a rider', 'main a[href$="/way"]'],
    'a rider to edit': ['a rider', 'main a[href$="/edit"]'],
    'a bag': ['/app/hub/bags', 'td a.main'],
    'a manifest': ['/app/hub/manifests', 'td a.main'],
    'a closed manifest': ['/app/hub/manifests?view=closed', 'td a.main'],
    'a trip': ['/app/hub/trips', 'td a.main'],
    'a completed return': ['/app/returns?view=done', 'td a.main'],
    'my run': ['/rider', 'a.run-card'],
    'my stop': ['my run', 'a.stop-link, main ul.log a'],
    'a price list': ['/app/prices', 'td a.main'],
    'a price version': ['a price list', 'main a[href*="/versions/0"]'],
    'a cash transfer': ['/app/cash/transfers', 'td a.main'],
    'a settlement': ['/app/settlements?view=done', 'td a.main'],
    'a new settlement': ['/app/settlements', 'main a[href*="/settlements/new/"]'],
    'an invoice': ['/app/invoices', 'td a.main'],
    'the account of a merchant': ['a merchant', 'main a[href$="/account"]'],
    'a journal entry': ['/app/accounts/journal', 'td a'],
    'my settlement': ['/merchant/settlements', 'td a.main'],
    'my shop': ['/merchant/shops', 'td a.main'],
    'an order': ['my shop', 'td a.main'],
    'the settings of my shop': ['my shop', 'main a[href$="/settings"]'],
    'a webhook': ['/merchant/api', 'main a[href*="/api/webhooks/0"]'],
    'the text of a message': ['/app/notifications', 'main td a'],
    'my invoice': ['/merchant/invoices', 'td a.main'],
    'a ticket': ['/app/support', 'td a.main, td.main a'],
    'my ticket': ['/merchant/support', 'main a[href*="/support/0"]'],
    'a franchise': ['/app/partners', 'main a[href*="/partners/0"]'],
    'a parcel with a carrier': ['/app/carriers', 'main a[href*="/shipments/0"]'],
    'a promise rule': ['/app/promises/rules', 'td a.main'],
    'a role': ['/app/roles', 'main a[href*="/app/roles/0"]'],
};

for (const [who, list] of Object.entries(pages)) {
    test.describe(who, () => {
        if (who !== 'guest') test.use({ storageState: states[who] });
        const base = { guest: '', admin, owner, merchant: owner, customer: owner, rider: owner }[who];

        for (const path of list) {
            test(path.replace(/^http:\/\//, ''), async ({ page, viewport }, info) => {
                const errors = [];
                page.on('pageerror', (e) => errors.push(String(e)));
                // A 4xx page is reported in the console too; those statuses are asserted below.
                page.on('console', (m) => { if (m.type() === 'error' && !m.text().includes('status of 4')) errors.push(m.text()); });

                // The map server belongs to others; tests do not ask it for anything.
                await page.route('https://tile.openstreetmap.org/**', (route) => route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg"/>' }));
                const address = async (name) => {
                    if (!viaList[name]) return base + name;
                    const [from, link] = viaList[name];
                    await page.goto(await address(from));
                    return page.locator(link).first().getAttribute('href');
                };
                const url = await address(path);
                const response = await page.goto(url);
                expect(response.status()).toBe(url.includes('volta.') ? 403 : 200);
                await page.evaluate(() => document.fonts.ready);

                const layout = await page.evaluate(() => {
                    const content = document.querySelector('.content');
                    return { overflow: document.documentElement.scrollWidth - innerWidth, share: content ? content.getBoundingClientRect().width / innerWidth : 1 };
                });
                expect(layout.overflow, 'horizontal overflow').toBeLessThanOrEqual(0);
                expect(layout.share, 'width of the main column').toBeGreaterThan(viewport.width < 992 ? 0.9 : 0.6);

                // Rules depend on markup and theme, not on every width: once per theme, and once on a phone.
                if (['laptop', 'tablet-dark'].includes(info.project.name)) return expect(errors).toEqual([]);
                const { violations } = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
                expect(violations.map((v) => `${v.id}: ${v.nodes.slice(0, 4).map((n) => `${n.target} ${n.any[0]?.message ?? ''}`).join(' | ')}`)).toEqual([]);
                expect(errors).toEqual([]);
            });
        }
    });
}
