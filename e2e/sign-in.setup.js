import { test } from '@playwright/test';
import { admin, company, signIn, states } from './support.js';

test('platform admin signs in', async ({ page }) => {
    await signIn(page, admin, 'admin@example.com');
    await page.context().storageState({ path: states.admin });
});

test('company owner signs in', async ({ page }) => {
    await signIn(page, company('karakoram'), 'bilal@karakoram.example');
    await page.context().storageState({ path: states.owner });
});

test('merchant, customer and rider sign in', async ({ browser }) => {
    for (const [who, email, area] of [['merchant', 'nadia@juniper.example', '/merchant'], ['customer', 'omid@example.com', '/account'], ['rider', 'adeel@karakoram.example', '/rider']]) {
        const page = await browser.newPage();
        await signIn(page, company('karakoram'), email, undefined, area);
        await page.context().storageState({ path: states[who] });
        await page.close();
    }
});
