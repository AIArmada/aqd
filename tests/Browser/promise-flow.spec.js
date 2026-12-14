import { expect, test } from '@playwright/test';

const variants = [
    {
        locale: 'en',
        viewport: { width: 1440, height: 900 },
        today: 'Today',
        create: 'New promise',
        who: 'Who?',
        amount: 'How much?',
        visibility: 'Who can see this promise?',
        save: 'Save promise',
        private: 'Only me',
        payment: 'Record payment',
        record: 'Record',
        evidence: 'Add evidence',
        file: 'Evidence file',
        link: 'Or link URL',
        saveEvidence: 'Save evidence',
        target: 'Evidence will be attached to this promise.',
        hide: 'Hide balances',
        show: 'Show balances',
    },
    {
        locale: 'ms',
        viewport: { width: 390, height: 844 },
        today: 'Hari ini',
        create: 'Janji baharu',
        who: 'Siapa?',
        amount: 'Berapa jumlahnya?',
        visibility: 'Siapa boleh melihat janji ini?',
        save: 'Simpan janji',
        private: 'Saya sahaja',
        payment: 'Rekod bayaran',
        record: 'Rekodkan',
        evidence: 'Tambah bukti',
        file: 'Fail bukti',
        link: 'Atau pautan URL',
        saveEvidence: 'Simpan bukti',
        target: 'Bukti akan dilampirkan pada janji ini.',
        hide: 'Sembunyikan baki',
        show: 'Paparkan baki',
    },
];

async function expectNoOverflow(page) {
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(true);
}

for (const variant of variants) {
    test.describe(variant.locale, () => {
        test.use({ viewport: variant.viewport, hasTouch: variant.locale === 'ms', isMobile: variant.locale === 'ms' });

        test('private capture, payment, evidence and navigation work in the browser', async ({ page }) => {
            const pageErrors = [];
            const dialogs = [];
            page.on('pageerror', error => pageErrors.push(error.message));
            page.on('dialog', async dialog => {
                dialogs.push(dialog.type());
                await dialog.dismiss();
            });

            await page.goto('/login');
            await page.locator('input[name="email"]').fill('test@example.com');
            await page.locator('input[name="password"]').fill('password');
            await page.getByTestId('login-button').click();
            await expect(page).toHaveURL(/\/p\/[^/]+\/today$/);
            const todayUrl = page.url();
            await page.goto('/locale/' + variant.locale);
            await page.goto(todayUrl);
            await expect(page.locator('html')).toHaveAttribute('lang', variant.locale);
            const main = page.locator('#main-content');
            await expect(main.getByText(variant.today, { exact: true }).first()).toBeVisible();
            await expectNoOverflow(page);

            const skip = page.locator('.app-skip-link');
            await skip.focus();
            await skip.press('Enter');
            await expect(main).toBeFocused();

            const reveal = main.getByRole('button', { name: variant.show, exact: true });
            await expect(reveal).toBeVisible();
            await reveal.click();
            const mask = main.getByRole('button', { name: variant.hide, exact: true });
            await expect(mask).toBeVisible();
            await mask.click();
            await expect(reveal).toBeVisible();

            await main.getByRole('link', { name: variant.create, exact: true }).click();
            await expect(page).toHaveURL(/\/promises\/create$/);
            const party = 'Browser ' + variant.locale + ' ' + Date.now();
            await expect(main.getByLabel(variant.visibility)).toHaveValue('private');
            await main.getByLabel(variant.who, { exact: true }).fill(party);
            await main.getByLabel(variant.amount, { exact: true }).fill('25.00');
            await expectNoOverflow(page);
            await expect(main.locator('form[wire\\:submit="save"]')).toHaveAttribute('data-dirty', 'true');
            const captureStarted = Date.now();
            await main.getByRole('button', { name: variant.save, exact: true }).click();
            await expect(page).toHaveURL(/\/promises\/[0-9a-f-]{36}$/);
            expect(dialogs).toEqual([]);
            await expect(main.getByText(variant.private, { exact: true }).first()).toBeVisible();
            console.log(variant.locale + ' capture submission: ' + (Date.now() - captureStarted) + 'ms');
            await expectNoOverflow(page);

            const summary = main.locator('#promise-summary');
            await summary.getByLabel(variant.payment, { exact: true }).fill('5.00');
            await summary.locator('form[wire\\:submit="recordPartial"]').getByRole('button', { name: variant.record, exact: true }).click();
            await expect(main.locator('#history').getByText(/(?:^|[^0-9])5\.00$/)).toBeVisible();
            await expect(main.locator('#history')).toHaveCount(1);

            const evidence = main.locator('#evidence');
            await evidence.getByRole('button', { name: variant.evidence, exact: true }).click();
            await expect(evidence.getByRole('status')).toHaveText(variant.target);
            await expect(evidence.getByLabel(variant.file, { exact: true })).toBeVisible();
            await evidence.getByLabel(variant.link, { exact: true }).fill('https://example.test/browser-receipt');
            await evidence.getByRole('button', { name: variant.saveEvidence, exact: true }).click();
            await expect(evidence.getByRole('link', { name: 'example.test', exact: true })).toBeVisible();
            await expectNoOverflow(page);
            expect(pageErrors).toEqual([]);
        });
    });
}
