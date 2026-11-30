import { defineConfig } from '@playwright/test';
export default defineConfig({
    testDir: './tests/e2e',
    testMatch: 'catalog-visual.spec.ts',
    workers: 1,
    reporter: 'list',
    use: { browserName: 'chromium' },
    outputDir: '/tmp/tmp-catalog-visual-results',
});
