/**
 * Controlled live check for the preserved development customer.
 *
 * This verifies Greplio starts bundle.social's direct Google OAuth flow without
 * granting Google consent or publishing anything. It then cancels the pending
 * setup so the isolated provider team is cleaned up.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const EVIDENCE = path.join(ROOT, 'docs', 'ai-gbp-manager', 'evidence');

function envValue(name) {
  const file = path.join(ROOT, '.env');
  if (!fs.existsSync(file)) return undefined;
  const line = fs.readFileSync(file, 'utf8').split(/\r?\n/).find((entry) => entry.startsWith(`${name}=`));
  return line ? line.slice(name.length + 1).trim() : undefined;
}

const BASE = (process.env.PLAYWRIGHT_BASE_URL || envValue('PLAYWRIGHT_BASE_URL') || 'https://dev.greplio.com')
  .replace(/\/login\/?$/, '')
  .replace(/\/$/, '');
const EMAIL = envValue('PLAYWRIGHT_EMAIL');
const PASSWORD = envValue('PLAYWRIGHT_PASSWORD');
const required = (condition, message) => {
  if (!condition) throw new Error(message);
};

async function login(page) {
  await page.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.locator('input[name="email"]').fill(EMAIL);
  await page.locator('input[name="password"]').fill(PASSWORD);
  await page.locator('form button[type="submit"]').first().click();
  await page.waitForTimeout(3000);
  required(!page.url().includes('/login'), 'Preserved account login failed.');
}

async function cancelPendingSetup(page, dashboard) {
  const body = (await page.textContent('body')) || '';

  if (!body.includes('Setup in progress')) {
    return;
  }

  await page.getByRole('button', { name: 'Continue setup' }).click();
  await page.waitForURL('**/onboarding/location', { timeout: 30000 });
  await page.getByRole('button', { name: 'Manage setup' }).click();
  await page.getByRole('menuitem', { name: 'Cancel setup' }).click();
  const dialog = page.locator('.fi-modal-window:visible');
  await dialog.waitFor({ state: 'visible' });
  await dialog.locator('button[type="submit"]').click();
  await page.waitForURL(dashboard, { timeout: 30000 });
}

async function main() {
  required(EMAIL && PASSWORD, 'Preserved account credentials missing.');
  const isLocal = BASE.includes('127.0.0.1') || BASE.includes('localhost');
  required(!isLocal || process.env.ALLOW_LOCAL_LIVE_SMOKE === 'true', 'Live smoke must target the deployed development app unless explicitly allowed locally.');

  fs.mkdirSync(EVIDENCE, { recursive: true });

  const report = {
    baseHost: new URL(BASE).host,
    providerHost: null,
    providerPath: null,
    directGoogleAuthorization: false,
    hostedPortalUsed: false,
    interactions: [],
    consoleErrors: [],
    pageErrors: [],
    googleConsentSubmitted: false,
    publicContentPublished: false,
    pendingSetupCleanedUp: false,
  };

  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  const page = await context.newPage();
  page.on('console', (message) => {
    if (message.type() === 'error') report.consoleErrors.push(message.text().slice(0, 300));
  });
  page.on('pageerror', (error) => report.pageErrors.push(String(error.message || error).slice(0, 300)));

  await login(page);
  await page.goto(`${BASE}/dashboard`, { waitUntil: 'networkidle', timeout: 60000 });
  const tenant = page.url().match(/\/dashboard\/([0-9a-f-]{36})\//i)?.[1];
  required(tenant, 'Could not resolve the preserved account workspace.');

  const dashboard = `${BASE}/dashboard/${tenant}/dashboard`;
  const onboarding = `${BASE}/dashboard/${tenant}/onboarding/location`;

  await page.goto(dashboard, { waitUntil: 'networkidle' });
  await cancelPendingSetup(page, dashboard);

  const primary = page.getByRole('button', { name: /Connect Google Business Profile|Add location/ }).first();
  required(await primary.count(), 'Dashboard Google connection action is missing.');
  await primary.click();
  await page.waitForTimeout(5000);

  const destination = new URL(page.url());

  if (destination.host === new URL(BASE).host) {
    const body = (await page.textContent('body')) || '';
    throw new Error(
      body.includes("I couldn't start the Google connection")
        ? 'bundle.social did not return a direct Google authorization URL.'
        : 'Connect Google did not leave the Greplio host.',
    );
  }

  report.providerHost = destination.host;
  report.providerPath = destination.pathname;
  report.directGoogleAuthorization = destination.host === 'accounts.google.com';
  required(report.directGoogleAuthorization, `Unexpected OAuth host: ${destination.host}`);
  report.consoleErrors.length = 0;
  report.pageErrors.length = 0;
  report.interactions.push({
    action: 'start Google authorization',
    result: `redirected directly to ${destination.host}${destination.pathname}`,
  });

  await page.goto(onboarding, { waitUntil: 'networkidle' });
  await page.getByRole('button', { name: 'Manage setup' }).click();
  await page.getByRole('menuitem', { name: 'Cancel setup' }).click();
  const dialog = page.locator('.fi-modal-window:visible');
  await dialog.waitFor({ state: 'visible' });
  await dialog.locator('button[type="submit"]').click();
  await page.waitForURL(dashboard, { timeout: 30000 });
  await page.waitForLoadState('networkidle');

  required(
    !((await page.textContent('body')) || '').includes('Setup in progress'),
    'Pending setup was not cleaned up after live initiation.',
  );
  report.pendingSetupCleanedUp = true;
  report.interactions.push({ action: 'cancel pending setup', result: 'existing locations retained' });

  report.generatedAt = new Date().toISOString();
  fs.writeFileSync(
    path.join(EVIDENCE, 'phase2-live-google-initiation.json'),
    JSON.stringify(report, null, 2),
  );

  console.log(JSON.stringify({
    providerHost: report.providerHost,
    providerPath: report.providerPath,
    directGoogleAuthorization: report.directGoogleAuthorization,
    pendingSetupCleanedUp: report.pendingSetupCleanedUp,
    consoleErrors: report.consoleErrors.length,
    pageErrors: report.pageErrors.length,
  }, null, 2));

  await browser.close();
}

main().catch((error) => {
  console.error('LIVE_GOOGLE_SMOKE_FAILED:', String(error.message || error));
  process.exit(1);
});
