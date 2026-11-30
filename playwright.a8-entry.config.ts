import { defineConfig } from '@playwright/test';
import base from './playwright.config';
export default defineConfig({
    ...base,
    testMatch: ['**/a8-entry.spec.ts'],
    testIgnore: [],
    workers: 1,
    fullyParallel: false,
    use: {
        ...base.use,
        baseURL: 'http://127.0.0.1:8018',
        timezoneId: 'America/Los_Angeles',
    },
    webServer: {
        command: 'php tests/Support/start-a8-entry-browser.php',
        url: 'http://127.0.0.1:8018/up',
        reuseExistingServer: false,
        timeout: 60000,
    },
});
