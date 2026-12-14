import { defineConfig } from '@playwright/test';

export default defineConfig({
    testDir: './tests/Browser',
    workers: 1,
    timeout: 60000,
    reporter: 'line',
    use: {
        baseURL: 'http://127.0.0.1:8000',
        testIdAttribute: 'data-test',
        browserName: 'chromium',
        reducedMotion: 'reduce',
    },
    webServer: {
        command: 'php artisan serve --host=127.0.0.1 --port=8000',
        url: 'http://127.0.0.1:8000',
        reuseExistingServer: false,
        timeout: 60000,
    },
});
