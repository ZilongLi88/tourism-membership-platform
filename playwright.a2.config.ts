import { defineConfig } from '@playwright/test';
import base from './playwright.config';

export default defineConfig({
    ...base,
    testMatch: '**/a2-session.spec.ts',
    testIgnore: [],
    workers: 1,
    fullyParallel: false,
    use: { ...base.use, baseURL: 'http://127.0.0.1:8012' },
    webServer: {
        command: 'php tests/Support/start-a2-browser.php',
        url: 'http://127.0.0.1:8012/up',
        reuseExistingServer: false,
        timeout: 60000,
    },
});
