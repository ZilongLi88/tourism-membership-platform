import { defineConfig } from '@playwright/test';
import base from './playwright.config';

export default defineConfig({
    ...base,
    testMatch: '**/a3-registration.spec.ts',
    testIgnore: [],
    workers: 1,
    fullyParallel: false,
    use: { ...base.use, baseURL: 'http://127.0.0.1:8013' },
    webServer: {
        command: 'php tests/Support/start-a3-browser.php',
        url: 'http://127.0.0.1:8013/up',
        reuseExistingServer: false,
        timeout: 60000,
    },
});
