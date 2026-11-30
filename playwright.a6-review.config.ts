import { defineConfig } from '@playwright/test';
import base from './playwright.a6-customer.config';
export default defineConfig({
    ...base,
    testMatch: [
        '**/a6-customer.spec.ts',
        '**/a6-membership.spec.ts',
        '**/a6-review.spec.ts',
    ],
    use: { ...base.use, baseURL: 'http://127.0.0.1:8019' },
    webServer: {
        command: 'php tests/Support/start-a6-review-browser.php',
        url: 'http://127.0.0.1:8019/up',
        reuseExistingServer: false,
        timeout: 60000,
    },
});
