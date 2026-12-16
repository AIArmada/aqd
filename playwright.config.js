import { defineConfig } from '@playwright/test';

if (process.env.APP_ENV !== 'testing' || process.env.DB_CONNECTION !== 'pgsql' || process.env.DB_DATABASE !== 'aqd_test' || process.env.DB_HOST !== '127.0.0.1') {
    throw new Error('Browser tests require APP_ENV=testing and a disposable local PostgreSQL aqd_test database.');
}

export default defineConfig({
    globalSetup: './tests/Browser/global-setup.js',
    testDir: './tests/Browser',
    workers: 1,
    timeout: 60000,
    reporter: 'line',
    use: {
        baseURL: 'http://localhost:8000',
        testIdAttribute: 'data-test',
        browserName: 'chromium',
        reducedMotion: 'reduce',
        actionTimeout: 10000,
        navigationTimeout: 15000,
    },
    webServer: {
        command: 'php artisan serve --host=127.0.0.1 --port=8000',
        url: 'http://127.0.0.1:8000',
        reuseExistingServer: false,
        timeout: 60000,
    },
});
