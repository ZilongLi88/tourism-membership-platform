import { defineConfig } from '@playwright/test';
import entry from './playwright.a8-entry.config';
export default defineConfig({ ...entry, testMatch: ['**/a8-booking.spec.ts'] });
