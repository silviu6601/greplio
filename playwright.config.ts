import './tests/e2e/support/load-env.js';
import { defineConfig } from '@playwright/test';
import path from 'path';
import { fileURLToPath } from 'url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));

const BASE_URL =
  process.env.PLAYWRIGHT_BASE_URL ||
  process.env.APP_URL ||
  'http://127.0.0.1:8000';

const EXPORTS_DIR = path.resolve(__dirname, 'storage/app/greplio/exports');
const acceptanceMode = process.env.QA_ACCEPTANCE === '1';

export default defineConfig({
  testDir: './tests/e2e',
  testMatch: /.*\.spec\.ts/,
  snapshotDir: './tests/e2e/snapshots',
  fullyParallel: false,
  forbidOnly: !!process.env.CI,
  retries: process.env.CI ? 1 : 0,
  workers: 1,
  timeout: 60000,
  expect: {
    timeout: 15000,
    toHaveScreenshot: {
      animations: 'disabled',
      caret: 'hide',
      threshold: 0.2,
    },
  },
  reporter: [
    [
      'html',
      {
        outputFolder: path.resolve(EXPORTS_DIR, 'playwright-report'),
        open: 'never',
      },
    ],
    ['list'],
    [
      'json',
      {
        outputFile: path.resolve(EXPORTS_DIR, 'playwright-results', 'results.json'),
      },
    ],
  ],
  outputDir: path.resolve(EXPORTS_DIR, 'playwright-results'),

  use: {
    baseURL: BASE_URL,
    trace: acceptanceMode ? 'on' : 'retain-on-failure',
    video: acceptanceMode ? 'on' : 'retain-on-failure',
    screenshot: acceptanceMode ? 'on' : 'only-on-failure',
    viewport: { width: 1440, height: 1000 },
    deviceScaleFactor: 1,
    locale: 'en-US',
    timezoneId: 'America/Chicago',
    colorScheme: 'light',
  },

  projects: [
    {
      name: 'desktop-chromium',
      use: {
        browserName: 'chromium',
        viewport: { width: 1440, height: 1000 },
      },
    },
    {
      name: 'tablet-chromium',
      use: {
        browserName: 'chromium',
        viewport: { width: 768, height: 1024 },
        isMobile: true,
        hasTouch: true,
      },
    },
    {
      name: 'mobile-chromium',
      use: {
        browserName: 'chromium',
        viewport: { width: 390, height: 844 },
        isMobile: true,
        hasTouch: true,
      },
    },
    {
      name: 'narrow-chromium',
      use: {
        browserName: 'chromium',
        viewport: { width: 320, height: 568 },
        isMobile: true,
        hasTouch: true,
      },
    },
    {
      name: 'firefox-compat',
      grep: /@compat/,
      use: {
        browserName: 'firefox',
        viewport: { width: 1440, height: 1000 },
      },
    },
    {
      name: 'webkit-compat',
      grep: /@compat/,
      use: {
        browserName: 'webkit',
        viewport: { width: 1440, height: 1000 },
      },
    },
  ],
});
