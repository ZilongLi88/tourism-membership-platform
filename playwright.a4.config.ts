import { defineConfig } from '@playwright/test';
import base from './playwright.config';

export default defineConfig({
    ...base,
    testMatch: '**/a4-recovery-profile.spec.ts',
    testIgnore: [],
    workers: 1,
    fullyParallel: false,
    use: { ...base.use, baseURL: 'http://127.0.0.1:8014' },
    webServer: {
        command: 'php tests/Support/start-a4-browser.php',
        url: 'http://127.0.0.1:8014/up',
        reuseExistingServer: false,
        timeout: 60000,
    },
});
