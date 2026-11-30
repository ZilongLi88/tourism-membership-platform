import { defineConfig } from '@playwright/test';
// Isolated frontend rendering only; no Laravel server or database.
export default defineConfig({
    testDir: './tests/e2e',
    testMatch: [
        'registration-validation.spec.ts',
        'registration-password.spec.ts',
    ],
    workers: 1,
    retries: 0,
    reporter: 'list',
    projects: [{ name: 'chromium', use: { browserName: 'chromium' } }],
});
