import { defineConfig, devices } from '@playwright/test';
import path from 'path';
import { fileURLToPath } from 'url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));

const BASE_URL =
  process.env.PLAYWRIGHT_BASE_URL ||
  process.env.APP_URL ||
  'http://127.0.0.1:8000';

const OUTPUT_DIR = path.resolve(
  __dirname,
  'storage/app/greplio/exports/playwright-results',
);

export default defineConfig({
  testDir: './tests/e2e',
  fullyParallel: false,
  forbidOnly: !!process.env.CI,
  retries: process.env.CI ? 1 : 0,
  workers: 1,
  reporter: [
    ['html', { outputFolder: path.resolve(__dirname, 'storage/app/greplio/exports/playwright-report') }],
    ['list'],
  ],
  outputDir: OUTPUT_DIR,

  use: {
    baseURL: BASE_URL,
    trace: 'retain-on-failure',
    video: 'retain-on-failure',
    screenshot: 'only-on-failure',
  },

  projects: [
    {
      name: 'chromium',
      use: { ...devices['Desktop Chrome'] },
    },
  ],

  timeout: 60000,
  expect: {
    timeout: 15000,
  },
});
