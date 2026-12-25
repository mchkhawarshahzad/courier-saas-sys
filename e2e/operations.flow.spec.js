import { execFileSync } from 'node:child_process';
import { expect, test } from '@playwright/test';
import { company, signIn } from './support.js';

const owner = company('karakoram');
/** What a scanner reads from an image. */
const scan = (path) => execFileSync('zbarimg', ['-q', '--raw', path], { encoding: 'utf8' }).trim().split('\n');

async function fillContact(page, party, name, city) {
    const field = (key) => page.locator(`#${party}-${key}`);
    await field('name').fill(name);
    await field('phone').fill('+92 300 7770001');
    await field('line1').fill('7 Test Lane');
    await field('city').fill(city);
}

test.describe('courier work', () => {
    test.use({ deviceScaleFactor: 2 }); // 192 dpi, a little coarser than a label printer
    test.beforeEach(({ page }) => signIn(page, owner, 'bilal@karakoram.example'));

    test('a parcel from booking to the customer’s tracking page', async ({ page }, info) => {
        test.setTimeout(60_000);
        await page.goto(`${owner}/app/shipments/new`);
        // Nothing filled in: the first problem gets the focus.
        await page.getByRole('button', { name: 'Book shipment' }).click();
        await expect(page.getByRole('alert')).toContainText('Some fields need attention.');
        await expect(page.locator('#sender-name')).toBeFocused();

        await page.getByLabel('Origin branch').selectOption({ label: 'LHE · Lahore Head Office' });
        await page.locator('#merchant').selectOption({ index: 1 });
        await expect(page.locator('#sender-company')).not.toHaveValue('');
        await fillContact(page, 'receiver', 'Browser Test', 'Karachi');
        await page.locator('#piece-0-weight').fill('2');
        await page.getByRole('button', { name: 'Add a piece' }).click();
        await expect(page.locator('#piece-1-weight')).toBeFocused();
        await page.locator('#piece-1-weight').fill('1.5');
        await page.getByRole('button', { name: 'Copy piece 2' }).click();
        await page.getByRole('button', { name: 'Remove piece 3' }).click();
        await page.locator('#cod').fill('2500');
        const price = page.getByRole('region', { name: 'Price' });
        await expect(price).toContainText('Charged for 3.5 kg');
        const cells = () => price.locator('td').allTextContents().then((all) => all.map((t) => Math.round(Number(t.replace(/[^\d.-]/g, '')) * 100)));
        await expect(price).toContainText('Cash on delivery fee');
        const amounts = await cells();
        expect(amounts.slice(0, -1).reduce((a, b) => a + b)).toBe(amounts.at(-1)); // the lines add up
        await expect(page.locator('#destination option').first()).toHaveText('Automatic: KHI · Karachi');
        const total = await price.locator('.total td').textContent();
        await page.getByRole('button', { name: 'Book shipment' }).click();
        await expect(page.getByText(/^Booked TRK/)).toBeVisible();
        await expect(page.locator('.sums .total td')).toHaveText(total);
        const number = await page.locator('h1').textContent();
        const shipment = page.url();

        const [label] = await Promise.all([page.waitForEvent('popup'), page.getByRole('link', { name: 'Label' }).click()]);
        await expect(label.locator('.label')).toHaveCount(2);
        const read = [];
        for (const i of [0, 1]) {
            const path = info.outputPath(`label-${i}.png`);
            await label.locator('.label').nth(i).screenshot({ path });
            read.push(...scan(path));
            const fits = await label.locator('.label').nth(i).evaluate((l) => l.querySelector('.codes').getBoundingClientRect().bottom <= l.getBoundingClientRect().bottom + 1);
            expect(fits, 'codes inside the label').toBe(true);
        }
        const tracking = `${owner}/track?n=${number}`;
        expect(read.sort()).toEqual([`${number}-01`, `${number}-02`, tracking, tracking].sort());
        await label.getByRole('link', { name: 'Use A4' }).click();
        await expect(label.locator('.label')).toHaveCount(2);
        expect((await label.locator('.label').first().boundingBox()).width).toBeCloseTo(105 / 25.4 * 96, 0);
        await label.close();
        const [bill] = await Promise.all([page.waitForEvent('popup'), page.getByRole('link', { name: 'Airway bill' }).click()]);
        await bill.locator('.bill').screenshot({ path: info.outputPath('bill.png') });
        expect(scan(info.outputPath('bill.png')).sort()).toEqual([number, tracking].sort());
        await bill.close();

        // Scan it in at the counter page for many parcels.
        await page.goto(`${owner}/app/shipments/update-many`);
        await page.getByLabel('Tracking numbers').fill(`${number}-01\nWRONG-1`);
        await page.getByLabel('New status').selectOption({ label: 'Received at origin' });
        await page.getByLabel('Branch').selectOption({ label: 'LHE · Lahore Head Office' });
        await page.getByRole('button', { name: 'Update shipments' }).click();
        await expect(page.getByText('1 of 2 updated')).toBeVisible();
        await expect(page.getByLabel('Tracking numbers')).toHaveValue('WRONG-1');

        await page.goto(shipment);
        await page.getByLabel('New status').selectOption({ label: 'On hold' });
        await expect(page.getByLabel('Branch')).toBeHidden();
        await expect(page.getByLabel('Remark')).toHaveAttribute('required', '');
        await page.getByLabel('Remark').fill('Waiting for the customer');
        await page.getByRole('button', { name: 'Change status' }).click();
        await expect(page.getByText('Status changed to "On hold".')).toBeVisible();

        await page.goto(tracking);
        await expect(page.getByText('On hold').first()).toBeVisible();
        await expect(page.locator('body')).not.toContainText('Browser Test');
        await expect(page.locator('body')).not.toContainText('Waiting for the customer');
    });

    test('a parcel handed over at the counter is received at once', async ({ page }) => {
        await page.goto(`${owner}/app/counter`);
        await fillContact(page, 'sender', 'Walk In', 'Lahore');
        await fillContact(page, 'receiver', 'Counter Test', 'Multan');
        await page.locator('#piece-0-weight').fill('0.8');
        await page.keyboard.press('Enter');
        await expect(page.getByText(/^Booked TRK/)).toBeVisible();
        await expect(page.locator('main')).toContainText('Received at origin');
    });

    test('a file is checked, corrected rows are listed and the rest is booked', async ({ page }) => {
        await page.goto(`${owner}/app/imports`);
        const stamp = Date.now();
        const csv = `receiver_name,receiver_phone,receiver_address,receiver_city,service,weight_kg\nImport ${stamp},+92 300 1234567,1 Road,Multan,STD,1\nBroken,+92 300 1234567,1 Road,Multan,XXX,1\n`;
        await page.getByLabel('CSV or Excel file').setInputFiles({ name: 'orders.csv', mimeType: 'text/csv', buffer: Buffer.from(csv) });
        await page.getByLabel('Merchant').selectOption({ index: 1 });
        await page.getByRole('button', { name: 'Upload and check' }).click();
        await expect(page.getByText('Unknown service code.')).toBeVisible();
        const [file] = await Promise.all([page.waitForEvent('download'), page.getByRole('link', { name: 'Download rows to correct' }).click()]);
        expect(file.suggestedFilename()).toBe('rows-to-correct.csv');
        await page.getByRole('button', { name: 'Book 1 shipment' }).click();
        await page.getByRole('navigation', { name: 'Rows' }).getByRole('link', { name: /Booked/ }).click();
        await expect(page.locator('td a.mono')).toHaveText(/^TRK/);
    });

    test('a branch and its rates are set up', async ({ page }) => {
        const code = `T${Date.now().toString(36).slice(-6)}`.toUpperCase();
        await page.goto(`${owner}/app/branches/new`);
        await page.getByLabel('Code', { exact: true }).fill(code);
        await page.getByLabel('Name', { exact: true }).fill(`Branch ${code}`);
        await page.getByLabel('Address', { exact: true }).fill('1 Road');
        await page.getByLabel('City').first().fill('Quetta');
        await page.getByRole('button', { name: 'Add an area' }).click();
        await page.locator('[data-row] input').first().fill('Quetta');
        await page.getByRole('button', { name: 'Add branch' }).click();
        await expect(page.getByText(`Branch ${code} added.`)).toBeVisible();
        await expect(page.getByText('Quetta, PK')).toBeVisible();
        await page.getByRole('button', { name: 'Close branch' }).click();
        await page.locator('dialog.confirm').getByRole('button', { name: 'Close branch' }).click();
        await expect(page.getByText(`Branch ${code} is closed.`)).toBeVisible();

        await page.goto(`${owner}/app/operations/services/new`);
        await page.getByLabel('Code', { exact: true }).fill(code);
        await page.getByLabel('Name').fill(`Service ${code}`);
        await page.getByLabel('Delivery time').fill('48');
        await page.getByRole('button', { name: 'Add service' }).click();
        await page.getByRole('button', { name: 'Add a price' }).click();
        await page.getByLabel('Price', { exact: true }).fill('75.5');
        await page.getByRole('button', { name: 'Save rates' }).click();
        await expect(page.getByLabel('Price', { exact: true })).toHaveValue('75.5');
        await page.getByLabel('In use').uncheck();
        await page.getByRole('button', { name: 'Save service' }).click();
        await expect(page.getByText(`Service ${code} saved.`)).toBeVisible();
    });

    test('a list is filtered, saved, selected and printed', async ({ page }) => {
        await page.goto(`${owner}/app/shipments?group=delivered`);
        const name = `Done ${Date.now()}`;
        await page.getByLabel('Save these filters as').fill(name);
        await page.getByRole('button', { name: 'Save filter' }).click();
        await page.goto(`${owner}/app/shipments`);
        await page.getByRole('link', { name, exact: true }).click();
        await expect(page.getByLabel('Stage')).toHaveValue('delivered');
        await expect(page.getByRole('button', { name: 'Labels' })).toBeDisabled();
        await page.getByLabel('Select page').check();
        const rows = await page.locator('[data-group="shipment"]').count();
        const [labels] = await Promise.all([page.waitForEvent('popup'), page.getByRole('button', { name: 'Labels' }).click()]);
        expect(await labels.locator('.label').count()).toBeGreaterThanOrEqual(rows);
        await labels.close();
        await page.getByRole('button', { name: `Delete filter ${name}` }).click();
        await expect(page.getByText('Filter deleted.')).toBeVisible();
    });

    test('a report is exported and downloaded', async ({ page }) => {
        for (const [button, ending] of [['CSV', 'csv'], ['Excel', 'xlsx'], ['PDF', 'pdf']]) {
            await page.goto(`${owner}/app/reports/undelivered`);
            await page.getByRole('button', { name: button }).click();
            const [file] = await Promise.all([page.waitForEvent('download'), page.getByRole('link', { name: 'Download' }).first().click()]);
            expect(file.suggestedFilename()).toMatch(new RegExp(`\\.${ending}$`));
        }
    });
});
