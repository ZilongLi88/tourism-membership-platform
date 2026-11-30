import { defineConfig } from '@playwright/test';
import base from './playwright.a7-integration.config';
export default defineConfig({
    ...base,
    testMatch: ['**/a13-business-journey.spec.ts'],
    retries: 0,
    outputDir: 'test-results/a13-1-primary',
    timeout: 120000,
    use: { ...base.use, baseURL: 'http://127.0.0.1:8018' },
    webServer: {
        command: 'php tests/Support/start-a13-browser.php',
        url: 'http://127.0.0.1:8018/up',
        reuseExistingServer: false,
        timeout: 60000,
    },
});
