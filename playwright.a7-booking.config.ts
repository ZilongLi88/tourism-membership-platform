import { defineConfig } from '@playwright/test';
import base from './playwright.config';
export default defineConfig({
    ...base,
    testMatch: ['**/a7-booking.spec.ts'],
    testIgnore: [],
    workers: 1,
    fullyParallel: false,
    use: {
        ...base.use,
        baseURL: 'http://127.0.0.1:8017',
        timezoneId: 'America/Los_Angeles',
    },
    webServer: {
        command: 'php tests/Support/start-a7-booking-browser.php',
        url: 'http://127.0.0.1:8017/up',
        reuseExistingServer: false,
        timeout: 60000,
    },
});
