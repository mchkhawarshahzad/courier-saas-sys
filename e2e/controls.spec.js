import { expect, test } from '@playwright/test';
import { admin, company, signIn } from './support.js';

// Each test signs in by itself: confirmation messages live in the session, and a shared one loses them to parallel tests.
const owner = company('karakoram');

test.describe('platform panel', () => {
    test.beforeEach(({ page }) => signIn(page, admin, 'admin@example.com'));

    test('a plan is created with added and removed prices, then deleted', async ({ page }) => {
        const name = `Pilot ${Date.now().toString(36)}`;
        await page.goto(`${admin}/plans/create`);
        await page.getByLabel('Name', { exact: true }).fill(name);
        const rows = page.locator('[data-price-row]');
        await expect(rows).toHaveCount(2);
        await rows.nth(1).locator('[data-price-remove]').click();
        await rows.nth(0).locator('input').fill('12.5');
        await page.getByRole('button', { name: 'Add price' }).click();
        await rows.nth(1).locator('select').first().selectOption('EUR');
        await rows.nth(1).locator('input').fill('11');
        await page.locator('#u-staff_users').check();
        await expect(page.locator('#f-staff_users')).toBeDisabled();
        await page.getByRole('button', { name: 'Save plan' }).click();
        await expect(page.getByText(`Plan ${name} created.`)).toBeVisible();

        await page.locator('main').getByRole('link', { name: new RegExp(name) }).first().click();
        expect((await rows.locator('input').evaluateAll((all) => all.map((i) => i.value))).sort()).toEqual(['11', '12.5']);
        await expect(page.locator('#u-staff_users')).toBeChecked();
        await page.getByRole('button', { name: 'Delete' }).click();
        await page.locator('dialog.confirm').getByRole('button', { name: 'Cancel' }).click();
        await expect(page.getByLabel('Name', { exact: true })).toHaveValue(name);
        await page.getByRole('button', { name: 'Delete' }).click();
        await page.locator('dialog.confirm').getByRole('button', { name: 'Delete' }).click();
        await expect(page.getByText(`Plan ${name} deleted.`)).toBeVisible();
    });

    test('quick search finds a company with the keyboard alone', async ({ page }) => {
        await page.goto(admin);
        await page.keyboard.press('Control+k');
        await page.keyboard.type('karak');
        await expect(page.getByRole('option', { name: /Karakoram/ })).toBeVisible();
        await page.keyboard.press('Enter');
        await expect(page.getByRole('heading', { level: 1, name: /Karakoram/ })).toBeVisible();
    });
});

test.describe('company panel', () => {
    test.beforeEach(({ page }) => signIn(page, owner, 'bilal@karakoram.example'));

    test('the theme and the folded menu are remembered', async ({ page }) => {
        await page.goto(`${owner}/app`);
        await page.getByRole('button', { name: 'Dark mode' }).click();
        await page.getByRole('button', { name: 'Collapse menu' }).click();
        await page.goto(`${owner}/app/staff`);
        await expect(page.locator('html')).toHaveAttribute('data-bs-theme', 'dark');
        expect((await page.locator('#side').boundingBox()).width).toBeLessThan(100);
    });

    test('checking a whole permission group, and a custom role', async ({ page }) => {
        const name = `Lead ${Date.now().toString(36)}`;
        await page.goto(`${owner}/app/roles/new`);
        await page.getByLabel('Name', { exact: true }).fill(name);
        const all = page.locator('[data-check-all]').first();
        await all.check();
        const boxes = page.locator(`[data-group="${await all.getAttribute('data-check-all')}"]`);
        for (const box of await boxes.all()) await expect(box).toBeChecked();
        await boxes.first().uncheck();
        await expect(all).not.toBeChecked();
        await page.getByRole('button', { name: /Create role|Save/ }).click();
        await expect(page.getByText(`Role ${name} created.`)).toBeVisible();
    });

    test('two-key shortcuts and Escape', async ({ page }) => {
        await page.goto(`${owner}/app`);
        await page.keyboard.press('/');
        await expect(page.locator('#palette')).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(page.locator('#palette')).toBeHidden();
    });

    test('the phone menu opens, traps nothing and closes', async ({ page }) => {
        await page.setViewportSize({ width: 360, height: 740 });
        await page.goto(`${owner}/app`);
        await expect(page.locator('#side')).not.toBeInViewport();
        await page.getByRole('button', { name: 'Open menu' }).click();
        await expect(page.locator('#side')).toBeInViewport();
        await page.keyboard.press('Escape');
        await expect(page.locator('#side')).not.toBeInViewport();
        await page.getByRole('button', { name: 'Open menu' }).click();
        await page.locator('#side').getByRole('link', { name: 'Staff', exact: true }).click();
        await expect(page).toHaveURL(`${owner}/app/staff`);
    });
});
