import { type Browser, type Page } from '@playwright/test';
import fs from 'fs';
import { storageStatePath } from './paths.js';

const EMAIL = process.env.PLAYWRIGHT_EMAIL;
const PASSWORD = process.env.PLAYWRIGHT_PASSWORD;

export async function authenticate(browser: Browser, baseURL: string): Promise<Page> {
  const STATE_PATH = storageStatePath();

  if (!EMAIL || !PASSWORD) {
    throw new Error(
      'Missing PLAYWRIGHT_EMAIL and/or PLAYWRIGHT_PASSWORD environment variables. ' +
        'Set them to authenticate via the login form.',
    );
  }

  let context;

  if (fs.existsSync(STATE_PATH)) {
    context = await browser.newContext({ storageState: STATE_PATH });
    const page = await context.newPage();
    return page;
  }

  context = await browser.newContext();
  const page = await context.newPage();

  await page.goto(baseURL + '/login', { waitUntil: 'networkidle' });

  const emailInput =
    page.locator('input[name="email"]').first() ||
    page.locator('input[type="email"]').first();
  await emailInput.fill(EMAIL);

  const passwordInput =
    page.locator('input[name="password"]').first() ||
    page.locator('input[type="password"]').first();
  await passwordInput.fill(PASSWORD);

  const submitButton =
    page.locator('button[type="submit"]').first() ||
    page.getByRole('button', { name: /log in|sign in|login/i }).first();
  await submitButton.click();

  await page.waitForURL('**/dashboard/**', { timeout: 15000 }).catch(() => {
  });

  await context.storageState({ path: STATE_PATH });

  return page;
}
