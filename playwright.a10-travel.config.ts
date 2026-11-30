import { defineConfig } from '@playwright/test';
import base from './playwright.a7-integration.config';
export default defineConfig({
    ...base,
    testMatch: ['**/a10-travel.spec.ts'],
    webServer: {
        command: 'php tests/Support/start-a10-travel-browser.php',
        url: 'http://127.0.0.1:8017/up',
        reuseExistingServer: false,
        timeout: 60000,
    },
});
