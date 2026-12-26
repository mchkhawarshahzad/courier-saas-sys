import { expect, test } from '@playwright/test';
import { company, signIn } from './support.js';

const site = company('karakoram');

/** A walk-in parcel, received at the counter. Returns its number. */
async function accept(page, to, receiver = 'Noor Receiver') {
    await page.goto(`${site}/app/counter`);
    await page.getByLabel('Branch').first().selectOption({ label: 'LHE · Lahore Head Office' }).catch(() => {});
    for (const [party, name, city] of [['sender', 'Walk In', 'Lahore'], ['receiver', receiver, to]]) {
        const field = (key) => page.locator(`#${party}-${key}`);
        await field('name').fill(name);
        await field('phone').fill('+92 300 7770002');
        await field('line1').fill('9 Test Lane');
        await field('city').fill(city);
    }
    await page.locator('#piece-0-weight').fill('1.2');
    await page.keyboard.press('Enter');
    await expect(page.getByText(/^Booked TRK/)).toBeVisible();
    return page.locator('h1').textContent();
}

async function scan(page, code, answer) {
    await page.locator('#scan-code').fill(code);
    await page.keyboard.press('Enter');
    await expect(page.locator('[data-scan-result]')).toContainText(answer);
}

const sees = (page, area, email) => signIn(page, site, email, undefined, area);

test('a rider delivers on the phone while the office watches', async ({ page: office, browser }) => {
    test.setTimeout(60_000);
    await sees(office, '/app', 'bilal@karakoram.example');
    const receiver = `Noor ${Date.now()}`;
    const number = await accept(office, 'Lahore', receiver);
    await office.goto(`${site}/app/dispatch`);
    const row = office.locator('tbody tr', { hasText: number });
    await row.getByRole('combobox').selectOption({ label: 'Rehan Dar' });
    await office.getByRole('button', { name: 'Assign', exact: true }).click();
    await expect(office.getByText('1 stop assigned.')).toBeVisible();
    await office.locator('[data-part=runs]').getByRole('link', { name: 'Rehan Dar' }).click();
    await expect(office.locator('html')).toHaveAttribute('data-live', 'on');

    const phone = await browser.newPage({ viewport: { width: 390, height: 800 }, isMobile: true, hasTouch: true, geolocation: { latitude: 31.52, longitude: 74.35 }, permissions: ['geolocation'] });
    await sees(phone, '/rider', 'rehan@karakoram.example');
    await phone.locator('a.run-card', { hasText: 'Today' }).click();
    await scan(phone, 'WRONG', 'No parcel has the code WRONG.');
    await phone.locator('#scan-code').fill(number);
    await phone.keyboard.press('Enter');
    const stop = phone.locator('li', { hasText: receiver }).first();
    await expect(stop.getByLabel('Loaded')).toBeVisible();
    const start = phone.getByRole('button', { name: 'Start run' });
    if (await start.isVisible()) await start.click();

    await stop.locator('a').click();
    await expect(phone.getByLabel('Handed to')).toHaveValue(receiver);
    await phone.getByLabel('Who is that?').selectOption({ label: 'Neighbour' });
    const amount = (await phone.locator('main').innerText()).match(/Collect PKR ([\d,.]+)/);
    if (amount) await phone.getByLabel('Amount collected').fill(amount[1].replace(/,/g, ''));
    await phone.locator('canvas').evaluate((c) => c.scrollIntoView({ block: 'center', behavior: 'instant' })); // clear of the bar at the bottom
    const pad = await phone.locator('canvas').boundingBox();
    await phone.mouse.move(pad.x + 30, pad.y + 40);
    await phone.mouse.down();
    await phone.mouse.move(pad.x + 160, pad.y + 60, { steps: 6 });
    await phone.mouse.up();
    await expect(phone.locator('[data-signature] input')).toHaveValue(/^data:image\/png/);
    await expect(phone.locator('[data-latitude]').first()).toHaveValue(/^31\.52/);
    await phone.getByRole('button', { name: 'Save delivery' }).click();
    await expect(phone.getByText('Delivery saved.')).toBeVisible();

    // The office did not touch its page.
    await expect(office.locator('main li', { hasText: number }).getByText('Done')).toBeVisible({ timeout: 8000 });
    await expect(office.locator('.page-head').getByText('On the road')).toBeVisible();
    await office.goto(`${site}/app/shipments?q=${number}`);
    await office.locator('td a.main').first().click();
    await expect.poll(() => office.locator('.proof-files img').evaluate((i) => i.naturalWidth)).toBeGreaterThan(100);
    await phone.close();
});

test('a parcel travels in a sealed bag to another branch', async ({ page }) => {
    test.setTimeout(60_000);
    await sees(page, '/app', 'bilal@karakoram.example');
    const number = await accept(page, 'Karachi');
    const between = async (button) => {
        await page.getByRole('button', { name: button }).click();
        const form = page.getByRole('dialog');
        await form.getByLabel('From').selectOption({ label: 'LHE · Lahore Head Office' });
        await form.getByLabel('To').selectOption({ label: 'KHI · Karachi' });
        await form.getByRole('button').last().click();
        await expect(page.locator('#scan-code')).toBeVisible();
        return page.locator('h1').textContent();
    };
    await page.goto(`${site}/app/hub/bags`);
    const bag = await between('Start a bag');
    const seal = `S${Date.now()}`;
    await scan(page, number, 'to Karachi');
    await page.getByLabel('Seal number').fill(seal);
    await page.getByRole('button', { name: 'Seal bag' }).click();
    await expect(page.getByText('Bag sealed.')).toBeVisible();

    await page.goto(`${site}/app/hub/manifests`);
    await between('Start a manifest');
    await scan(page, bag, 'Added');
    await expect(page.locator('[data-part=items]')).toContainText(`seal ${seal}`);
    await page.getByLabel('Vehicle').selectOption({ index: 1 });
    await page.getByLabel('Name of the driver').fill('Dost');
    await page.getByRole('button', { name: 'Dispatch now' }).click();
    await expect(page.getByText('Manifest dispatched.')).toBeVisible();
    await scan(page, bag, 'Received');
    await page.getByRole('button', { name: 'Finish counting' }).click();
    await page.locator('dialog.confirm').getByRole('button', { name: 'Finish counting' }).click();
    await expect(page.getByText('Everything is counted.')).toBeVisible();
    await page.goto(`${site}/track?n=${number}`);
    await expect(page.locator('main')).toContainText('Arrived at the delivery branch');
});

test('an area is drawn on the map', async ({ page }) => {
    await page.route('https://tile.openstreetmap.org/**', (route) => route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg"/>' }));
    await sees(page, '/app', 'bilal@karakoram.example');
    await page.goto(`${site}/app/dispatch/zones/new`);
    const name = `Drawn ${Date.now()}`;
    await page.getByLabel('Name', { exact: true }).fill(name);
    for (const position of [{ x: 120, y: 80 }, { x: 320, y: 90 }, { x: 260, y: 260 }, { x: 20, y: 280 }]) await page.locator('.map').click({ position });
    await page.getByRole('button', { name: 'Undo point' }).click();
    expect(JSON.parse(await page.locator('[name=polygon]').inputValue())).toHaveLength(3);
    await page.getByRole('button', { name: 'Save area' }).click();
    await expect(page.getByText(`${name} saved.`)).toBeVisible();
    await page.getByRole('link', { name }).click();
    expect(JSON.parse(await page.locator('[name=polygon]').inputValue())).toHaveLength(3);
});
