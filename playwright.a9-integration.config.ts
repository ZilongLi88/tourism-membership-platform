import { defineConfig } from '@playwright/test';
import base from './playwright.a7-integration.config';
export default defineConfig({
    ...base,
    testMatch: ['**/a9-integration.spec.ts'],
});
