import { expect, test } from '@playwright/test';

test('offline capture encrypts drafts at rest and syncs only after review', async ({ page, context }) => {
    await page.goto('/login');
    await page.locator('input[name="email"]').fill('browser-offline@example.com');
    await page.locator('input[name="password"]').fill('password');
    await page.getByTestId('login-button').click();
    await expect(page).toHaveURL(/\/p\/[^/]+\/today$/);
    const profileId = page.url().match(/\/p\/([^/]+)\//)[1];

    await page.goto(`/p/${profileId}/imports`);
    const form = page.locator('#offline-capture-form');
    await expect(form).toBeVisible();

    await context.setOffline(true);
    await form.locator('input[name="partyName"]').fill('Offline Secret Party');
    await form.locator('input[name="amount"]').fill('42.50');
    await form.locator('input[name="currency"]').fill('MYR');
    await form.locator('input[name="description"]').fill('Offline queued capture');
    await page.locator('#offline-passphrase').fill('offline-passphrase-9');
    await form.locator('button[type="submit"]').click();

    await expect(page.locator('#offline-capture-status')).toContainText('Saved on this device');
    const stored = await page.evaluate(() => Object.values(localStorage).join('\n'));
    expect(stored).not.toContain('Offline Secret Party');
    expect(stored).not.toContain('42.50');
    expect(stored).not.toContain('Offline queued capture');
    await expect(page.locator('#offline-queue-count')).toContainText('1 encrypted');

    await context.setOffline(false);
    await page.locator('#offline-passphrase').fill('offline-passphrase-9');
    await page.locator('#offline-review-btn').click();
    await expect(page.locator('#offline-queue-list')).toContainText('42.50');
    await page.locator('#offline-sync-btn').click();

    await expect(page.locator('#offline-queue-count')).toContainText('0 encrypted');
    await expect(page.getByText('Offline queued capture').first()).toBeVisible();
});
