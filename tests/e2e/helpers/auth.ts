import { type Browser, type Page } from '@playwright/test';
import fs from 'fs';
import { storageStatePath } from './paths.js';

const EMAIL = process.env.PLAYWRIGHT_EMAIL;
const PASSWORD = process.env.PLAYWRIGHT_PASSWORD;

function isValidStorageState(path: string): boolean {
  try {
    const content = fs.readFileSync(path, 'utf8');
    if (content.trim().length === 0) return false;
    JSON.parse(content);
    return true;
  } catch {
    return false;
  }
}

export async function authenticate(browser: Browser, baseURL: string): Promise<Page> {
  const STATE_PATH = storageStatePath();

  if (!EMAIL || !PASSWORD) {
    throw new Error(
      'Missing PLAYWRIGHT_EMAIL and/or PLAYWRIGHT_PASSWORD environment variables. ' +
        'Set them to authenticate via the login form.',
    );
  }

  let context;

  if (fs.existsSync(STATE_PATH) && isValidStorageState(STATE_PATH)) {
    context = await browser.newContext({ storageState: STATE_PATH });
    const page = await context.newPage();
    return page;
  }

  context = await browser.newContext();
  const page = await context.newPage();

  let loginUrl: string;
  try {
    const parsed = new URL(baseURL);
    loginUrl = parsed.origin + '/login';
  } catch {
    loginUrl = baseURL.replace(/\/+$/, '') + '/login';
  }

  await page.goto(loginUrl, { waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(2000);

  const emailInput = page.locator('input[name="email"]').first();
  await emailInput.waitFor({ state: 'visible', timeout: 10000 });
  await emailInput.fill(EMAIL);

  const passwordInput = page.locator('input[name="password"]').first();
  await passwordInput.waitFor({ state: 'visible', timeout: 5000 });
  await passwordInput.fill(PASSWORD);

  const loginButton = page.locator('form').first().locator('button[type="submit"]').first();

  await Promise.all([
    page.waitForURL('**/dashboard/**', { timeout: 15000 }).catch(() => {}),
    loginButton.click(),
  ]);

  await page.waitForTimeout(2000);
  await page.waitForLoadState('networkidle').catch(() => {});

  await context.storageState({ path: STATE_PATH });

  return page;
}
