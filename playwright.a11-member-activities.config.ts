import { defineConfig } from '@playwright/test';
import base from './playwright.a11-activities.config';
export default defineConfig({
    ...base,
    testMatch: ['**/a11-member-activities.spec.ts'],
    webServer: {
        command: 'php tests/Support/start-a11-member-activity-browser.php',
        url: 'http://127.0.0.1:8017/up',
        reuseExistingServer: false,
        timeout: 60000,
    },
});
