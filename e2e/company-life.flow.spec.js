import { expect, test } from '@playwright/test';
import { admin, central, company, mailedLink, signIn } from './support.js';

/** One company from sign-up to a support visit, through the screens real people use. */
test('sign-up, approval, setup, invitation, support access', async ({ browser }) => {
    test.setTimeout(60_000);
    const slug = `swift-${Date.now().toString(36)}`;
    const home = company(slug);
    const ownerMail = `amara@${slug}.example`;
    const visitor = await (await browser.newContext()).newPage();
    const staff = await (await browser.newContext()).newPage();
    await signIn(staff, admin, 'admin@example.com');
    staff.setDefaultTimeout(8000);
    visitor.setDefaultTimeout(8000);

    await test.step('a visitor signs up', async () => {
        await visitor.goto(central);
        await visitor.getByLabel('Pick your web address').fill('karakoram');
        await expect(visitor.locator('[data-slug-answer]')).toContainText(/taken|not available/i);
        await visitor.getByLabel('Pick your web address').fill(slug);
        await expect(visitor.locator('[data-slug-answer]')).toContainText(/free|available/i);
        await visitor.getByRole('button', { name: 'Continue to sign-up' }).click();
        await expect(visitor.getByLabel('Web address')).toHaveValue(slug);
        await visitor.getByLabel('Company name').fill('Swift Parcels');
        await visitor.getByLabel('Country').selectOption('KE');
        await visitor.getByLabel('Your name').fill('Amara Obi');
        await visitor.getByLabel('Phone').fill('+254 700 000000');
        await visitor.getByLabel('Work email').fill(ownerMail);
        await visitor.getByRole('radio', { name: /Professional/ }).check();
        await visitor.getByRole('button', { name: 'Send sign-up' }).click();
        await expect(visitor.getByText(ownerMail)).toBeVisible();
        await visitor.goto(`${home}/app/login`);
        await expect(visitor.getByRole('heading', { name: 'Waiting for approval' })).toBeVisible();
    });

    await test.step('the platform approves it', async () => {
        await staff.goto(`${admin}/companies?q=${slug}`);
        await staff.locator('td a.main').click();
        await staff.getByRole('button', { name: 'Approve', exact: true }).click();
        const dialog = staff.getByRole('dialog');
        await expect(dialog.getByLabel('Price per period')).toHaveValue(/^149(\.0+)?$/);
        await dialog.getByLabel('Billed').selectOption('annual');
        await expect(dialog.getByLabel('Price per period')).toHaveValue(/^1490(\.0+)?$/);
        await dialog.getByRole('button', { name: 'Approve company' }).click();
        await expect(staff.getByText('Subscription: trial')).toBeVisible();
    });

    await test.step('the owner chooses a password and sets up', async () => {
        await visitor.goto(mailedLink(ownerMail, '/set-password/'));
        await visitor.getByLabel('New password').fill('amara-password-1');
        await visitor.getByLabel('Repeat password').fill('amara-password-1');
        await visitor.getByRole('button', { name: 'Save and sign in' }).click();
        await expect(visitor.getByRole('heading', { name: 'Set up Swift Parcels' })).toBeVisible();
        await visitor.getByLabel('Address').fill('1 Moi Avenue');
        await visitor.getByLabel('City').fill('Nairobi');
        await visitor.getByRole('button', { name: 'Save and continue' }).click();
        await expect(visitor.getByLabel('Currency')).toHaveValue('KES');
        await visitor.getByRole('button', { name: 'Save and continue' }).click();
        await visitor.locator('input[name="brand_color"]').last().fill('#7a1f5c');
        await visitor.getByRole('button', { name: 'Save and continue' }).click();
        await visitor.getByRole('button', { name: 'Continue', exact: true }).click(); // the team
        await visitor.getByRole('button', { name: 'Continue', exact: true }).click(); // merchants and customers from a file
        await visitor.getByRole('button', { name: 'Book the sample' }).click();
        await expect(visitor.getByText('SAMPLE', { exact: true })).toBeVisible();
        await visitor.goto(`${home}/app`);
        await expect(visitor).toHaveURL(`${home}/app`);
        expect(await visitor.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--brand').trim())).toBe('#7a1f5c');
    });

    await test.step('the owner invites an auditor, who sees only what an auditor may', async () => {
        await visitor.goto(`${home}/app/staff/new`);
        await visitor.getByLabel('Full name').fill('Lena Auditor');
        await visitor.getByLabel('Email').fill(`lena@${slug}.example`);
        await visitor.getByRole('checkbox', { name: /^Auditor/ }).check();
        await visitor.getByRole('button', { name: 'Send invitation' }).click();
        await expect(visitor.getByText(`Invitation sent to lena@${slug}.example.`)).toBeVisible();

        const lena = await (await browser.newContext()).newPage();
        await lena.goto(mailedLink(`lena@${slug}.example`, '/set-password/'));
        await lena.getByLabel('New password').fill('lena-password-1');
        await lena.getByLabel('Repeat password').fill('lena-password-1');
        await lena.getByRole('button', { name: 'Save and sign in' }).click();
        await lena.getByRole('link', { name: 'Staff', exact: true }).click();
        await expect(lena.getByText('Amara Obi')).toBeVisible();
        await expect(lena.getByRole('link', { name: 'Invite staff' })).toHaveCount(0);
        expect((await lena.goto(`${home}/app/staff/new`)).status()).toBe(403);
    });

    await test.step('support enters only with approval, and leaves when it is withdrawn', async () => {
        await staff.getByRole('button', { name: 'Request support access' }).click();
        const dialog = staff.getByRole('dialog');
        await dialog.getByLabel('Reason').fill('short');
        await dialog.getByRole('button', { name: 'Send request' }).click();
        await expect(staff.getByRole('dialog').getByText(/at least 10/)).toBeVisible(); // Reopens with the mistake marked.
        await staff.getByRole('dialog').getByLabel('Reason').fill('Checking the logo upload you reported');
        await staff.getByRole('dialog').getByRole('button', { name: 'Send request' }).click();
        await expect(staff.getByText(/has to approve it/)).toBeVisible();
        await expect(staff.getByRole('button', { name: 'Enter', exact: true })).toHaveCount(0);

        await visitor.goto(`${home}/app/support-access`);
        await visitor.getByRole('button', { name: 'Approve' }).click();
        await visitor.locator('dialog.confirm').getByRole('button', { name: 'Approve' }).click();
        await expect(visitor.getByText('Access approved.')).toBeVisible();

        await staff.reload();
        await staff.getByRole('button', { name: 'Enter', exact: true }).click();
        await expect(staff.locator('.support-bar')).toContainText('Read only');
        expect((await staff.goto(`${home}/app/settings`)).status()).toBe(200);

        await visitor.reload();
        await visitor.getByRole('button', { name: 'End access' }).click();
        await expect(visitor.getByText('Access ended.')).toBeVisible();
        await staff.goto(`${home}/app/settings`);
        await expect(staff.getByText('Support access has ended.')).toBeVisible();
        await expect(staff.getByRole('button', { name: 'Sign in' })).toBeVisible();
    });

    await test.step('suspension reaches the owner at once', async () => {
        await staff.goto(`${admin}/companies?q=${slug}`);
        await staff.locator('td a.main').click();
        await staff.waitForURL(/\/companies\/\w+$/);
        await staff.getByRole('button', { name: 'Suspend', exact: true }).click();
        await staff.getByRole('dialog').getByLabel('Reason').fill('Testing suspension');
        await staff.getByRole('button', { name: 'Suspend company' }).click();
        await expect(staff.getByRole('button', { name: 'Reactivate' })).toBeVisible();
        await visitor.goto(`${home}/app`);
        await expect(visitor.getByRole('heading', { name: 'Account suspended' })).toBeVisible();
        await staff.getByRole('button', { name: 'Reactivate' }).click();
        await staff.locator('dialog.confirm').getByRole('button', { name: 'Reactivate' }).click();
        await expect(staff.getByRole('button', { name: 'Suspend', exact: true })).toBeVisible();
        await visitor.goto(`${home}/app`);
        await expect(visitor.getByRole('button', { name: 'Your account' })).toBeVisible();
    });
});

test('a wrong password says so and keeps the address', async ({ page }) => {
    await page.goto(`${company('karakoram')}/app/login`);
    await page.getByLabel('Email').fill('bilal@karakoram.example');
    await page.getByLabel('Password', { exact: true }).fill('wrong');
    await page.getByRole('button', { name: 'Sign in' }).click();
    await expect(page.getByText('The email or password is not correct.')).toBeVisible();
    await expect(page.getByLabel('Email')).toHaveValue('bilal@karakoram.example');
    await signIn(page, company('karakoram'), 'bilal@karakoram.example');
});
