import { defineConfig } from '@playwright/test';
import base from './playwright.config';

export default defineConfig({
    ...base,
    testMatch: '**/a5-member.spec.ts',
    testIgnore: [],
    workers: 1,
    fullyParallel: false,
    use: {
        ...base.use,
        baseURL: 'http://127.0.0.1:8016',
        timezoneId: 'America/Los_Angeles',
    },
    webServer: {
        command: 'php tests/Support/start-a5-member-browser.php',
        url: 'http://127.0.0.1:8016/up',
        reuseExistingServer: false,
        timeout: 60000,
    },
});
