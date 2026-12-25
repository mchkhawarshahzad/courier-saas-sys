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
