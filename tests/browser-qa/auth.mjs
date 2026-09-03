import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright-core';
import { AUTH_STATE_PATH, ensureDirs, qaCredentials } from './common.mjs';

ensureDirs();

async function main() {
  const creds = qaCredentials();
  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  const page = await context.newPage();

  if (fs.existsSync(AUTH_STATE_PATH)) {
    const stored = JSON.parse(fs.readFileSync(AUTH_STATE_PATH, 'utf8'));
    await context.addCookies(stored.cookies || []);
  }

  await page.goto(creds.loginUrl, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.waitForTimeout(1200);
  const emailInput = page.locator('input[type="email"], input[name="email"]').first();
  await emailInput.waitFor({ state: 'visible', timeout: 20000 });
  await emailInput.fill(creds.email);
  const passwordInput = page.locator('input[type="password"]').first();
  await passwordInput.waitFor({ state: 'visible', timeout: 10000 });
  await passwordInput.fill(creds.password);
  await page.locator('form button[type="submit"]').first().click();
  await page.waitForURL('**/dashboard/**', { timeout: 60000 }).catch(() => {});
  await page.waitForTimeout(2500);
  if (page.url().includes('/login')) {
    throw new Error('Login did not complete.');
  }
  const state = await context.storageState();
  fs.writeFileSync(AUTH_STATE_PATH, JSON.stringify(state), { mode: 0o600 });
  fs.chmodSync(AUTH_STATE_PATH, 0o600);
  console.log('AUTH_OK email=' + creds.email);
  console.log('AUTH_STATE=' + AUTH_STATE_PATH);
  await browser.close();
}

main().catch((err) => {
  console.error('AUTH_FAILED:', String(err && err.message ? err.message : err));
  process.exit(1);
});
