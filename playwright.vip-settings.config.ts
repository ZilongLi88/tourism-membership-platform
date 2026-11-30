import { defineConfig } from '@playwright/test';

// Browser-only component/transport checks. No Laravel server, credentials, fixtures or database.
export default defineConfig({
    testDir: './tests/e2e',
    testMatch: 'admin-vip-settings.spec.ts',
    workers: 1,
    retries: 0,
    reporter: 'list',
    projects: [{ name: 'chromium', use: { browserName: 'chromium' } }],
});
