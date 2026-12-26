import { expect, test } from '@playwright/test';
import { company, signIn } from './support.js';

const site = company('karakoram');
const money = (text) => Number(text.match(/PKR ([\d,.]+)/)[1].replace(/,/g, ''));
const till = async (page) => money(await page.locator('.figure-cell', { hasText: 'In the till' }).innerText());

test('collected cash goes from the door to the bank account of the merchant', async ({ page: office, browser }) => {
    test.setTimeout(90_000);
    await signIn(office, site, 'bilal@karakoram.example');

    // A parcel of a merchant with cash on delivery, brought to the counter.
    await office.goto(`${site}/app/counter`);
    await office.getByLabel('Branch').first().selectOption({ label: 'LHE · Lahore Head Office' }).catch(() => {});
    const shop = office.locator('#merchant');
    await shop.selectOption(await shop.locator('option', { hasText: 'Juniper Home' }).getAttribute('value'));
    const receiver = `Cash ${Date.now()}`;
    for (const [key, value] of [['name', receiver], ['phone', '+92 300 7770003'], ['line1', '4 Money Lane'], ['city', 'Lahore']]) await office.locator(`#receiver-${key}`).fill(value);
    await office.locator('#piece-0-weight').fill('1');
    await office.locator('#cod').fill('9500');
    await office.keyboard.press('Enter');
    await expect(office.getByText(/^Booked TRK/)).toBeVisible();
    const number = (await office.locator('h1').textContent()).trim();
    await office.goto(`${site}/app/dispatch`);
    await office.locator('tbody tr', { hasText: number }).getByRole('combobox').selectOption({ label: 'Adeel Aslam' });
    await office.getByRole('button', { name: 'Assign', exact: true }).click();
    await expect(office.getByText('1 stop assigned.')).toBeVisible();

    const phone = await browser.newPage({ viewport: { width: 390, height: 800 }, isMobile: true, hasTouch: true });
    await signIn(phone, site, 'adeel@karakoram.example', undefined, '/rider');
    await phone.locator('a.run-card', { hasText: 'Today' }).click();
    await phone.locator('#scan-code').fill(number);
    await phone.keyboard.press('Enter');
    const stop = phone.locator('li', { hasText: receiver }).first();
    await expect(stop.getByLabel('Loaded')).toBeVisible();
    const start = phone.getByRole('button', { name: 'Start run' });
    if (await start.isVisible()) await start.click();
    await stop.locator('a').click();
    await phone.getByLabel('Amount collected').fill('9500');
    await phone.getByRole('button', { name: 'Save delivery' }).click();
    await expect(phone.getByText('Delivery saved.')).toBeVisible();

    // Only this parcel is handed in; whatever else the rider carries stays with them.
    await phone.goto(`${site}/rider/cash`);
    for (const box of await phone.locator('input[name="collections[]"]').all()) {
        const label = await box.evaluate((e) => e.labels[0].textContent);
        await box.setChecked(label.includes(number));
    }
    await phone.getByRole('button', { name: 'Hand in at Lahore Head Office' }).click();
    await expect(phone.locator('main')).toContainText('Being counted');

    // The office counts, one note short at first.
    await office.goto(`${site}/app/cash`);
    await office.locator('#branch').selectOption({ label: 'LHE · Lahore Head Office' });
    await expect(office.locator('.page-head p')).toContainText('LHE · Lahore Head Office');
    await expect(office.locator('h2', { hasText: 'Count now' })).toBeVisible();
    const before = await till(office);
    await office.locator('li', { hasText: 'PKR 9,500.00' }).getByRole('link', { name: 'Count', exact: true }).last().click();
    const counted = office.getByLabel('Counted amount');
    await counted.fill('9400');
    await office.getByRole('button', { name: 'Confirm' }).click();
    await expect(office.getByText(/but PKR 9,500.00 is expected/).first()).toBeVisible();
    await counted.fill('9500');
    await office.getByRole('button', { name: 'Confirm' }).click();
    await expect(office.getByText('Counted. The amount is right.')).toBeVisible();
    await expect(office.locator('.panel', { hasText: 'Details' }).last()).toContainText('PKR 9,500.00');
    await office.goto(`${site}/app/cash`);
    await office.locator('#branch').selectOption({ label: 'LHE · Lahore Head Office' });
    // Another test may take cash at this counter in the same second.
    await expect.poll(() => till(office)).toBeGreaterThanOrEqual(before + 9500);

    // One person prepares, another approves and pays.
    await office.goto(`${site}/app/settlements`);
    await office.locator('tr', { hasText: 'Juniper Home' }).getByRole('link', { name: 'Prepare' }).click();
    await expect(office.locator('main')).toContainText(number);
    await office.getByRole('button', { name: 'Prepare settlement' }).click();
    await expect(office.getByText('You prepared this, so someone else must approve it.')).toBeVisible();
    const address = office.url();
    const finance = await browser.newPage();
    await signIn(finance, site, 'lin@karakoram.example');
    await finance.goto(address);
    await finance.getByRole('button', { name: 'Approve' }).click();
    await expect(finance.locator('.toasts .toast-note')).toBeVisible();
    await finance.waitForLoadState();
    await finance.getByRole('button', { name: 'Pay out' }).click();
    const form = finance.getByRole('dialog');
    const bank = form.getByLabel('From').locator('option', { hasText: 'Main account' });
    await form.getByLabel('From').selectOption(await bank.getAttribute('value'));
    await form.getByLabel('Bank account of the merchant').selectOption({ index: 1 });
    await form.getByRole('button', { name: 'Pay out' }).click();
    await expect(finance.locator('.toasts')).toContainText('Payout ordered.');
    const net = money(await finance.locator('.figure-cell', { hasText: 'To pay' }).innerText());
    const settlement = await finance.locator('main .mono').first().textContent();
    await finance.goto(`${site}/app/payouts`);
    await finance.locator('tr', { hasText: settlement }).getByRole('button', { name: 'Confirm' }).click();
    const reference = `TRF${Date.now()}`;
    await finance.getByRole('dialog').getByLabel('Bank reference').fill(reference);
    await finance.getByRole('dialog').getByRole('button', { name: 'Confirm' }).click();
    await expect(finance.locator('.toasts')).toContainText('Confirmed.');
    await finance.goto(address);
    await expect(finance.locator('.page-head')).toContainText('Completed');

    // The merchant sees the same amount.
    const merchant = await browser.newPage();
    await signIn(merchant, site, 'nadia@juniper.example', undefined, '/merchant');
    await merchant.goto(`${site}/merchant/settlements`);
    await merchant.getByRole('link', { name: settlement }).click();
    await expect(merchant.locator('main')).toContainText(number);
    await expect(merchant.locator('main')).toContainText(reference);
    expect(money(await merchant.locator('.figure-cell', { hasText: 'For you' }).innerText())).toBe(net);
    for (const p of [phone, finance, merchant]) await p.close();
});

test('a new price is published and charged from today', async ({ page }) => {
    const base = company('baltica');
    await signIn(page, base, 'piotr@baltica.example');
    const price = async () => {
        await page.goto(`${base}/app/prices/calculator?${new URLSearchParams({ service: await service(), currency: 'PLN', from_country: 'PL', from_city: 'Gdynia', to_country: 'PL', to_city: 'Krakow', weight: '0.5' })}`);
        return page.locator('main').innerText();
    };
    const service = async () => {
        await page.goto(`${base}/app/prices/calculator`);
        return page.getByLabel('Service').locator('option', { hasText: 'Standard' }).getAttribute('value');
    };
    await page.goto(`${base}/app/prices`);
    await page.locator('tr', { hasText: 'Everyone' }).locator('a.main').click();
    await page.getByRole('button', { name: /Change prices|Open the draft/ }).click();
    const amount = page.locator('#r0-s0-amount');
    await amount.fill('77.70');
    await page.getByRole('button', { name: 'Save draft' }).click();
    await expect(page.getByText('Draft saved.')).toBeVisible();
    expect(await price()).not.toContain('77.70');
    await page.goto(`${base}/app/prices`);
    await page.locator('tr', { hasText: 'Everyone' }).locator('a.main').click();
    await page.getByRole('button', { name: 'Open the draft' }).click();
    await page.getByRole('button', { name: 'Publish', exact: true }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Publish prices' }).click();
    await expect(page.getByText(/published/i).first()).toBeVisible();
    expect(await price()).toContain('77.70');
});
