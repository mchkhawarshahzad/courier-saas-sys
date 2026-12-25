import { readFileSync, existsSync } from 'node:fs';
import { expect } from '@playwright/test';

const port = 8100;
export const central = `http://courier.localhost:${port}`;
export const admin = `http://admin.courier.localhost:${port}`;
export const company = (slug) => `http://${slug}.courier.localhost:${port}`;
export const password = 'demo-password-1';
export const states = { admin: 'storage/e2e/admin.json', owner: 'storage/e2e/owner.json', merchant: 'storage/e2e/merchant.json', customer: 'storage/e2e/customer.json', rider: 'storage/e2e/rider.json' };

export async function signIn(page, base, email, secret = password, area = '/app') {
    await page.goto(base + (base === admin ? '/login' : `${area}/login`));
    // The customer page has a second form, to open an account.
    await page.getByLabel('Email').first().fill(email);
    await page.getByLabel('Password', { exact: true }).fill(secret);
    await page.getByRole('button', { name: 'Sign in' }).click();
    await expect(page.getByRole('button', { name: ['/account', '/rider'].includes(area) ? 'Sign out' : 'Your account' })).toBeVisible();
}

/** The newest link sent to this address, read from the mail log. */
export function mailedLink(email, containing) {
    const log = existsSync('storage/logs/mail.log') ? readFileSync('storage/logs/mail.log', 'utf8') : '';
    const letter = log.split(/^(?=\[\d{4}-\d\d-\d\d)/m).filter((m) => m.includes(`To: ${email}`) || m.includes(`<${email}>`)).pop() ?? '';
    const link = letter.match(new RegExp(`https?://\\S*${containing}[\\w/-]*`))?.[0];
    expect(link, `a ${containing} link mailed to ${email}`).toBeTruthy();
    return link;
}
