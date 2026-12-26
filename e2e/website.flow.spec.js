import { execFileSync } from 'node:child_process';
import { expect, test } from '@playwright/test';
import { company, mailedLink, signIn } from './support.js';

const site = company('karakoram');
const scan = (path) => execFileSync('zbarimg', ['-q', '--raw', path], { encoding: 'utf8' }).trim().split('\n');
const id = () => Date.now().toString(36);

async function contact(page, party, name, city) {
    for (const [key, value] of Object.entries({ name, phone: '+92 300 7770001', line1: '7 Test Lane', city })) await page.locator(`#${party}-${key}`).fill(value);
}

async function choosePassword(page, link) {
    await page.goto(link);
    await page.getByLabel('New password').fill('long-password-1');
    await page.getByLabel('Repeat password').fill('long-password-1');
    await page.getByRole('button', { name: 'Save and sign in' }).click();
}

test('a visitor checks a price, books, prints the label and tracks the parcel', async ({ page }, info) => {
    test.setTimeout(60_000);
    await page.goto(site);
    await page.getByRole('tab', { name: 'Track' }).focus();
    await page.keyboard.press('ArrowRight'); // tabs work with the arrow keys
    await expect(page.getByRole('tab', { name: 'Price' })).toBeFocused();
    await page.locator('#quick-weight').fill('2');
    await page.getByRole('button', { name: 'See prices' }).click();
    const offer = page.locator('main').getByRole('link', { name: /Book/ }).last();
    await offer.click();
    await expect(page).toHaveURL(/\/book\?/);
    await expect(page.locator('#piece-0-weight')).toHaveValue('2');

    await page.getByRole('button', { name: 'Book shipment' }).click();
    await expect(page.getByRole('alert')).toContainText('Some fields need attention.');
    await expect(page.locator('#sender-name')).toBeFocused();
    await contact(page, 'sender', 'Vera Visitor', 'Lahore');
    await contact(page, 'receiver', 'Rafiq Receiver', 'Karachi');
    await expect(page.locator('#cod')).toHaveCount(0); // money is only collected for merchants
    const total = await page.locator('.price-box .total td').textContent();
    await page.getByRole('button', { name: 'Book shipment' }).click();
    await expect(page.getByRole('heading', { name: 'Your shipment is booked' })).toBeVisible();
    await expect(page.locator('.sums .total td')).toHaveText(total);
    const number = await page.locator('.w-done .number').textContent();

    const [label] = await Promise.all([page.waitForEvent('popup'), page.getByRole('link', { name: 'Print label' }).click()]);
    await expect(label.locator('.label')).toHaveCount(1);
    await label.locator('.label').screenshot({ path: info.outputPath('label.png'), scale: 'device' });
    expect(scan(info.outputPath('label.png'))).toContain(`${site}/track?n=${number}`);
    await label.close();
    await page.getByRole('link', { name: 'Track it' }).click();
    await expect(page.locator('main')).toContainText(number);
});
test.use({ deviceScaleFactor: 2 });

test('a business applies, is checked, approved and books many parcels at once', async ({ browser }) => {
    test.setTimeout(90_000);
    const email = `shop-${id()}@example.com`;
    const shop = await (await browser.newContext()).newPage();
    const staff = await (await browser.newContext()).newPage();
    const name = `Test Shop ${id()}`;

    await test.step('application', async () => {
        await shop.goto(`${site}/merchants`);
        await shop.getByLabel('Business name').fill(name);
        await shop.getByLabel('Parcels a month').selectOption({ index: 1 });
        await shop.getByLabel('Address', { exact: true }).fill('9 Market Street');
        await shop.getByLabel('City').fill('Lahore');
        await shop.locator('#contact-name').fill('Sam Shop');
        await shop.locator('#email').fill(email);
        await shop.locator('#phone').fill('+92 300 7770002');
        await shop.getByLabel(/I accept the/).check();
        await shop.getByRole('button', { name: 'Send application' }).click();
        await expect(shop.getByRole('heading', { name: 'Look in your inbox' })).toBeVisible();
        await choosePassword(shop, mailedLink(email, '/set-password/'));
        await expect(shop.getByText('We are checking your application')).toBeVisible();
        await shop.goto(`${site}/merchant/business`);
        await shop.getByLabel('File').setInputFiles({ name: 'registration.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF') });
        await shop.getByRole('button', { name: /Send|Upload/ }).click();
        await expect(shop.getByText('Document received.', { exact: false })).toBeVisible();
    });

    await test.step('approval', async () => {
        await signIn(staff, site, 'bilal@karakoram.example');
        await staff.goto(`${site}/app/merchants?status=pending&q=${encodeURIComponent(name)}`);
        await staff.locator('td a.main', { hasText: name }).click();
        await expect(staff.getByText('registration.pdf')).toBeVisible();
        await staff.getByRole('button', { name: 'Approve' }).click();
        await expect(staff.locator('main').getByText('Active', { exact: true }).first()).toBeVisible();
    });

    await test.step('bulk booking from pasted cells', async () => {
        await shop.goto(`${site}/merchant/bulk`);
        await shop.locator('#row-0-name').evaluate((field) => {
            const data = new DataTransfer();
            data.setData('text', 'Ali Raza\t+92 300 1110001\t1 Canal Road\tKarachi\nNoor Jamil\t+92 300 1110002\t2 Canal Road\tIslamabad');
            field.dispatchEvent(new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true }));
        });
        await expect(shop.locator('#row-1-city')).toHaveValue('Islamabad');
        await shop.locator('#row-0-weight').fill('1.5');
        await shop.getByRole('button', { name: 'Book all' }).click();
        await expect(shop.locator('#row-1-weight')).toHaveClass(/is-invalid/);
        await shop.locator('#row-1-weight').fill('2');
        await shop.getByRole('button', { name: 'Book all' }).click();
        await expect(shop.getByText('2 shipments booked')).toBeVisible();
    });

    await test.step('a pickup is asked for and accepted', async () => {
        await shop.goto(`${site}/merchant/requests/new/pickup`);
        for (const box of await shop.locator('.pick-list input').all()) await box.check();
        await shop.getByRole('button', { name: 'Send request' }).click();
        await expect(shop.getByText('Your request is sent.', { exact: false })).toBeVisible();
        await staff.goto(`${site}/app/requests?kind=pickup`);
        const row = staff.getByRole('row').filter({ hasText: name });
        await row.getByRole('button', { name: 'Accept' }).click();
        await expect(staff.getByText('Request accepted.')).toBeVisible();
        await shop.goto(`${site}/merchant/shipments`);
        await expect(shop.getByRole('cell', { name: 'Pickup requested' })).toHaveCount(2);
    });
});

test('the page builder changes the website', async ({ page }) => {
    test.setTimeout(60_000);
    const slug = `offer-${id()}`;
    await signIn(page, site, 'bilal@karakoram.example');
    await page.goto(`${site}/app/website/pages`);
    await page.getByRole('button', { name: 'New page', exact: true }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Page title').fill('Summer offer');
    await dialog.getByLabel('Address').fill(slug);
    await dialog.getByRole('button', { name: 'Create draft' }).click();
    await expect(page.getByLabel('Page title')).toHaveValue('Summer offer');

    await page.getByRole('button', { name: 'Add a section' }).click();
    await page.locator('.section-picker').getByRole('button', { name: /^Opening with tracking/ }).click();
    const added = page.locator('ol.sections > li').last();
    await page.getByRole('button', { name: 'Save page' }).click();
    await expect(added).toHaveClass(/bad/); // the heading is missing
    await added.getByLabel('Heading').fill('Ten percent off');
    await page.getByLabel('Status').selectOption('published');
    await page.getByRole('button', { name: 'Save page' }).click();
    await expect(page.getByText('Saved. The page is live.')).toBeVisible();
    await page.goto(`${site}/${slug}`);
    await expect(page.getByRole('heading', { name: 'Ten percent off' })).toBeVisible();

    await page.goto(`${site}/app/website/images`);
    const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64');
    await page.locator('input[type=file]').setInputFiles({ name: 'dot.png', mimeType: 'image/png', buffer: png });
    await page.getByRole('button', { name: 'Upload' }).click();
    await expect(page.getByText('Image added.')).toBeVisible();
});

test('the language switch keeps the page, and Arabic reads from the right', async ({ page }) => {
    await page.goto(`${company('delta-parcel')}/contact`);
    await page.getByRole('button', { name: /^Language/ }).click();
    await page.getByRole('link', { name: 'العربية' }).first().click();
    await expect(page).toHaveURL(`${company('delta-parcel')}/ar/contact`);
    const box = (selector) => page.locator(selector).first().boundingBox();
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    expect((await box('header .brand, header a')).x).toBeGreaterThan(600);
    await expect(page.locator('h1')).toHaveText(/[\u0600-\u06ff]/);
});
