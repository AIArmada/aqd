import { expect, test } from '@playwright/test';
import { readFile } from 'node:fs/promises';

const variants = [
    {
        locale: 'en',
        today: 'Today',
        create: 'New record',
        who: 'Who?',
        amount: 'How much?',
        visibility: 'Who can see this record?',
        save: 'Save record',
        private: 'Only me',
        payment: 'Record payment',
        record: 'Record',
        evidence: 'Add evidence',
        file: 'Evidence file',
        link: 'Or link URL',
        saveEvidence: 'Save evidence',
        target: 'Evidence will be attached to this record.',
        hide: 'Hide balances',
        show: 'Show balances',
        back: '← Back to records',
        people: 'People',
        searchPeople: 'Search people in this profile',
        privateNote: 'My private note',
        saveNote: 'Save private note',
        noteSaved: 'Private note saved.',
        statement: 'Download CSV statement',
        plans: 'Plans',
        plansTitle: 'Budgets and plans',
        income: 'Income',
        essentials: 'Essentials',
        reserve: 'Reserve',
        starts: 'Starts',
        ends: 'Ends',
        createPeriod: 'Create period',
        generate: 'Generate plan',
        generatePrompt: 'Generate a plan to see suggested allocations.',
        planTitle: 'Repayment plan',
        planSaved: 'Plan generated. Record balances are unchanged.',
    },
    {
        locale: 'ms',
        today: 'Hari ini',
        create: 'Rekod baharu',
        who: 'Siapa?',
        amount: 'Berapa jumlahnya?',
        visibility: 'Siapa boleh melihat rekod ini?',
        save: 'Simpan rekod',
        private: 'Saya sahaja',
        payment: 'Rekod bayaran',
        record: 'Rekodkan',
        evidence: 'Tambah bukti',
        file: 'Fail bukti',
        link: 'Atau pautan URL',
        saveEvidence: 'Simpan bukti',
        target: 'Bukti akan dilampirkan pada rekod ini.',
        hide: 'Sembunyikan baki',
        show: 'Paparkan baki',
        back: '← Kembali ke rekod',
        people: 'Individu',
        searchPeople: 'Cari individu dalam profil ini',
        privateNote: 'Nota peribadi saya',
        saveNote: 'Simpan nota peribadi',
        noteSaved: 'Nota peribadi disimpan.',
        statement: 'Muat turun penyata CSV',
        plans: 'Pelan',
        plansTitle: 'Belanjawan dan pelan',
        income: 'Pendapatan',
        essentials: 'Keperluan asas',
        reserve: 'Simpanan',
        starts: 'Bermula',
        ends: 'Berakhir',
        createPeriod: 'Cipta tempoh',
        generate: 'Jana pelan',
        generatePrompt: 'Jana pelan untuk melihat agihan yang dicadangkan.',
        planTitle: 'Pelan pembayaran balik',
        planSaved: 'Pelan dijana. Baki rekod tidak berubah.',
    },
];

async function expectNoOverflow(page) {
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(true);
}

const viewports = [
    { name: 'desktop', viewport: { width: 1440, height: 900 }, mobile: false },
    { name: 'mobile', viewport: { width: 390, height: 844 }, mobile: true },
];

for (const variant of variants.flatMap(locale => viewports.map(viewport => ({ ...locale, ...viewport })))) {
    test.describe(variant.locale + ' ' + variant.name, () => {
        test.use({ viewport: variant.viewport, hasTouch: variant.mobile, isMobile: variant.mobile });

        test('private capture, payment, evidence and navigation work in the browser', async ({ page }) => {
            const pageErrors = [];
            const dialogs = [];
            page.on('pageerror', error => pageErrors.push(error.message));
            page.on('dialog', async dialog => {
                dialogs.push(dialog.type());
                await dialog.dismiss();
            });

            await page.goto('/');
            await page.locator('.landing-language-switch a[lang="' + variant.locale + '"]').click();
            await expect(page.locator('html')).toHaveAttribute('lang', variant.locale);
            await expect(page.locator('meta[name="application-name"]')).toHaveAttribute('content', 'aqd');
            await expect(page).toHaveTitle(/aqd/);
            await expect(page.getByRole('heading', { level: 1 })).toHaveCount(1);
            await expectNoOverflow(page);
            const publicSkip = page.locator('.landing-skip-link');
            await publicSkip.focus();
            await publicSkip.press('Enter');
            await expect(page.locator('#main-content')).toBeFocused();

            const footer = page.locator('.landing-footer');
            const retentionLink = footer.locator('a[href$="/legal/retention"]');
            const deletionLink = footer.locator('a[href$="/legal/deletion"]');
            await expect(retentionLink).toBeVisible();
            await expect(deletionLink).toBeVisible();
            await deletionLink.focus();
            await expect(deletionLink).toBeFocused();
            expect(await deletionLink.evaluate(link => link.getBoundingClientRect().height)).toBeGreaterThanOrEqual(44);
            await deletionLink.press('Enter');
            await expect(page).toHaveURL(/\/legal\/deletion$/);
            await expect(page.getByRole('heading', { level: 1 })).toHaveCount(1);
            await expectNoOverflow(page);

            await page.goto('/login');
            await expect(page.locator('html')).toHaveAttribute('lang', variant.locale);
            await expect(page.locator('meta[name="application-name"]')).toHaveAttribute('content', 'aqd');
            await expect(page).toHaveTitle(/aqd/);
            await page.locator('input[name="email"]').fill('browser-' + variant.locale + '-' + variant.name + '@example.com');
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
            await expect(page).toHaveURL(/\/records\/create$/);
            const party = 'Browser ' + variant.locale + ' ' + variant.name + ' ' + Date.now();
            await expect(main.getByLabel(variant.visibility)).toHaveValue('private');
            await main.getByLabel(variant.who, { exact: true }).fill(party);
            await main.getByLabel(variant.amount, { exact: true }).fill('25.00');
            await expectNoOverflow(page);
            await expect(main.locator('form[wire\\:submit="save"]')).toHaveAttribute('data-dirty', 'true');
            await main.getByRole('link', { name: variant.back, exact: true }).click();
            await expect(page).toHaveURL(/\/records\/create$/);
            await expect.poll(() => dialogs).toEqual(['confirm']);
            await expect(main.getByLabel(variant.who, { exact: true })).toHaveValue(party);
            await expect(main.getByLabel(variant.amount, { exact: true })).toHaveValue('25.00');
            dialogs.length = 0;

            await main.getByLabel(variant.amount, { exact: true }).fill('invalid');
            await main.getByRole('button', { name: variant.save, exact: true }).click();
            await expect(main.getByRole('alert').first()).toBeVisible();
            await expect(page).toHaveURL(/\/records\/create$/);
            await expect(main.locator('form[data-dirty]')).toHaveAttribute('data-dirty', 'true');
            expect(dialogs).toEqual([]);
            await main.getByLabel(variant.amount, { exact: true }).fill('25.00');

            const captureStarted = Date.now();
            await main.getByRole('button', { name: variant.save, exact: true }).click();
            await expect(page).toHaveURL(/\/records\/[0-9a-f-]{36}$/);
            expect(dialogs).toEqual([]);
            await expect(main.getByText(variant.private, { exact: true }).first()).toBeVisible();
            console.log(variant.locale + ' ' + variant.name + ' capture submission: ' + (Date.now() - captureStarted) + 'ms');
            await expectNoOverflow(page);

            const recordUrl = page.url();
            const summary = main.locator('#record-summary');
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
            const navigation = variant.mobile ? page.getByTestId('mobile-primary-navigation') : page;
            await navigation.getByRole('link', { name: variant.people, exact: true }).first().click();
            console.log(variant.locale + ' ' + variant.name + ' opened People');
            await expect(page).toHaveURL(/\/people$/);
            await main.getByLabel(variant.searchPeople, { exact: true }).fill(party);
            await main.getByRole('link').filter({ hasText: party }).click();
            await expect(page).toHaveURL(/\/people\/[0-9a-f-]{36}$/);
            console.log(variant.locale + ' ' + variant.name + ' opened relationship');
            await expect(main.getByText(party, { exact: true }).first()).toBeVisible();
            await expectNoOverflow(page);
            const note = 'Browser-only private note ' + party;
            await main.getByLabel(variant.privateNote, { exact: true }).fill(note);
            await main.getByRole('button', { name: variant.saveNote, exact: true }).click();
            await expect(main.getByText(variant.noteSaved, { exact: true })).toBeVisible();
            await page.reload();
            await expect(main.getByLabel(variant.privateNote, { exact: true })).toHaveValue(note);
            const [download] = await Promise.all([
                page.waitForEvent('download', { timeout: 10000 }),
                main.getByRole('link', { name: variant.statement, exact: true }).click(),
            ]);
            expect(download.suggestedFilename()).toBe('aqd-relationship-statement.csv');
            const csv = await readFile(await download.path(), 'utf8');
            expect(csv).toContain(party);
            expect(csv).toMatch(/current_balance,,,,to_pay,,,MYR,2000,/);
            expect(csv).not.toContain(note);
            const plansLink = navigation.getByRole('link', { name: variant.plans, exact: true }).first();
            await plansLink.focus();
            await plansLink.press('Enter');
            await expect(page).toHaveURL(/\/plans$/);
            await expect(main.getByText(variant.plansTitle, { exact: true }).first()).toBeVisible();
            const year = 2031 + (variant.locale === 'ms' ? 2 : 0) + (variant.mobile ? 1 : 0);
            await main.getByLabel(variant.starts, { exact: true }).fill(year + '-01-01');
            await main.getByLabel(variant.ends, { exact: true }).fill(year + '-01-31');
            await main.getByLabel(variant.income, { exact: true }).fill('100000.00');
            await main.getByLabel(variant.essentials, { exact: true }).fill('0.00');
            await main.getByLabel(variant.reserve, { exact: true }).fill('0.00');
            const createPeriod = main.getByRole('button', { name: variant.createPeriod, exact: true });
            await createPeriod.focus();
            await createPeriod.press('Enter');
            await expect(page).toHaveURL(/\/plans\/[0-9a-f-]{36}$/);
            await expect(main.getByText(variant.planTitle, { exact: true }).first()).toBeVisible();
            await expect(main.getByText(variant.generatePrompt, { exact: true })).toBeVisible();
            await main.getByRole('button', { name: variant.generate, exact: true }).click();
            await expect(main.getByRole('status').filter({ hasText: variant.planSaved })).toBeVisible();
            await expect(main.getByText(variant.generatePrompt, { exact: true })).toHaveCount(0);
            await expectNoOverflow(page);
            await page.goto(recordUrl);
            await expect(main.locator('#record-summary').getByText(/(?:^|[^0-9])20\.00$/).first()).toBeVisible();
            expect(pageErrors).toEqual([]);
        });
    });
}

test('narrow viewport landing keeps policy links, explanatory text and keyboard FAQ usable with reduced motion', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });

    for (const width of [320, 720]) {
        await page.setViewportSize({ width, height: 900 });

        for (const locale of ['en', 'ms']) {
            await page.goto('/');
            await page.locator('.landing-language-switch a[lang="' + locale + '"]').click();
            await expect(page.locator('html')).toHaveAttribute('lang', locale);
            await expectNoOverflow(page);
            expect(await page.locator('.landing-feature-card p').first().evaluate(element => parseFloat(getComputedStyle(element).fontSize))).toBeGreaterThanOrEqual(14);
            expect(await page.locator('html').evaluate(element => getComputedStyle(element).scrollBehavior)).toBe('auto');

            const faq = page.locator('.landing-faq').first();
            const summary = faq.locator('summary');
            await summary.focus();
            await expect(summary).toBeFocused();
            if (await faq.getAttribute('open') === null) {
                await summary.press('Enter');
            }
            await expect(faq).toHaveAttribute('open', '');
            expect(await faq.locator('p').first().evaluate(element => parseFloat(getComputedStyle(element).fontSize))).toBeGreaterThanOrEqual(14);

            const deletion = page.locator('.landing-footer a[href$="/legal/deletion"]');
            await deletion.scrollIntoViewIfNeeded();
            await deletion.focus();
            await expect(deletion).toBeFocused();
            await expect(deletion).toBeInViewport();
            expect(await deletion.evaluate(element => element.getBoundingClientRect().height)).toBeGreaterThanOrEqual(44);
            await expectNoOverflow(page);
        }
    }
});
