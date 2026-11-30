import { defineConfig } from '@playwright/test';
import base from './playwright.a7-integration.config';
export default defineConfig({
    ...base,
    testMatch: ['**/a13-negative.spec.ts', '**/a11-member-activities.spec.ts'],
    retries: 0,
    outputDir: 'test-results/a13-2-negative',
    webServer: {
        command: 'php tests/Support/start-a13-negative-browser.php',
        url: 'http://127.0.0.1:8017/up',
        reuseExistingServer: false,
        timeout: 60000,
    },
});
