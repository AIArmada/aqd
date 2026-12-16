import { expect, test } from '@playwright/test';

test('native passkey registration, login, confirmation and revocation work with UUID credentials', async ({ page }) => {
    test.setTimeout(90000);
    const authenticatorSession = await page.context().newCDPSession(page);
    await authenticatorSession.send('WebAuthn.enable');
    const { authenticatorId } = await authenticatorSession.send('WebAuthn.addVirtualAuthenticator', {
        options: {
            protocol: 'ctap2',
            transport: 'internal',
            hasResidentKey: true,
            hasUserVerification: true,
            isUserVerified: true,
            automaticPresenceSimulation: true,
        },
    });

    const credentialName = 'Browser virtual authenticator';
    page.on('response', async response => {
        const path = new URL(response.url()).pathname;
        if (path.startsWith('/passkeys/confirm') || path === '/passkeys/login' || path === '/user/passkeys') {
            const body = response.request().method() === 'POST' ? await response.json().catch(() => ({})) : {};
            console.log('WebAuthn ' + response.request().method() + ' ' + path + ': ' + response.status() + ' ' + (body.message || body.redirect || ''));
        }
    });
    const logout = async () => {
        await page.getByTestId('sidebar-menu-button').first().click();
        await page.getByTestId('logout-button').first().click();
        await page.goto('/login');
        await expect(page).toHaveURL(/\/login$/);
    };

    try {
        await page.goto('/locale/en');
        await page.goto('/login');
        await page.locator('input[name="email"]').fill('browser-passkeys@example.com');
        await page.locator('input[name="password"]').fill('password');
        await page.getByTestId('login-button').click();
        await expect(page).toHaveURL(/\/p\/[^/]+\/today$/);

        await page.goto('/settings/security');
        await page.locator('input[name="password"]').fill('password');
        await page.getByTestId('confirm-password-button').click();
        await expect(page).toHaveURL(/\/settings\/security$/);

        await page.getByRole('button', { name: 'Add passkey', exact: true }).click();
        await page.getByLabel('Passkey name', { exact: true }).fill(credentialName);
        await page.getByRole('button', { name: 'Register passkey', exact: true }).click();
        await expect(page.getByText(credentialName, { exact: true })).toBeVisible();
        const { credentials } = await authenticatorSession.send('WebAuthn.getCredentials', { authenticatorId });
        expect(credentials).toHaveLength(1);

        await logout();
        await page.getByRole('button', { name: 'Sign in with a passkey', exact: true }).click();
        await expect(page).toHaveURL(/\/p\/[^/]+\/today$/);

        await page.goto('/settings/security');
        const [confirmation] = await Promise.all([
            page.waitForResponse(response => new URL(response.url()).pathname === '/passkeys/confirm' && response.request().method() === 'POST', { timeout: 15000 }),
            page.getByRole('button', { name: 'Confirm with passkey', exact: true }).click(),
        ]);
        expect(confirmation.ok(), 'Native passkey confirmation must succeed').toBe(true);
        await expect(page).toHaveURL(/\/settings\/security$/);
        await expect(page.getByText(credentialName, { exact: true })).toBeVisible();

        await page.getByRole('button', { name: 'Remove passkey ' + credentialName, exact: true }).click();
        await page.getByRole('button', { name: 'Remove passkey', exact: true }).click();
        await expect(page.getByText(credentialName, { exact: true })).toHaveCount(0);
        await expect(page.getByText('No passkeys yet', { exact: true })).toBeVisible();

        await logout();
        await page.getByRole('button', { name: 'Sign in with a passkey', exact: true }).click();
        await expect(page.getByRole('alert')).toBeVisible();
        await expect(page).toHaveURL(/\/login$/);
    } finally {
        await authenticatorSession.send('WebAuthn.removeVirtualAuthenticator', { authenticatorId });
        await authenticatorSession.detach();
    }
});
