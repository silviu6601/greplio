/**
 * Read-only browser acceptance for the preserved development customer.
 *
 * Starts and cancels an incomplete add-location setup, opens the existing
 * connected location's contextual actions, and inspects confirmation/reconnect
 * pages without disconnecting or removing the location.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = path.join(ROOT, 'docs', 'ai-gbp-manager', 'screenshots');
const EVIDENCE = path.join(ROOT, 'docs', 'ai-gbp-manager', 'evidence');

function envValue(name) {
  const file = path.join(ROOT, '.env');
  if (!fs.existsSync(file)) return undefined;
  const line = fs.readFileSync(file, 'utf8').split(/\r?\n/).find((entry) => entry.startsWith(`${name}=`));
  return line ? line.slice(name.length + 1).trim() : undefined;
}

const BASE = (envValue('PLAYWRIGHT_BASE_URL') || 'https://dev.greplio.com')
  .replace(/\/login\/?$/, '')
  .replace(/\/$/, '');
const EMAIL = envValue('PLAYWRIGHT_EMAIL');
const PASSWORD = envValue('PLAYWRIGHT_PASSWORD');
const VIEWPORTS = [
  ['320', 320, 720],
  ['390', 390, 844],
  ['768', 768, 1024],
  ['1440', 1440, 1000],
];
const required = (condition, message) => {
  if (!condition) throw new Error(message);
};

async function login(page) {
  await page.context().clearCookies();
  await page.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.locator('input[name="email"]').fill(EMAIL);
  await page.locator('input[name="password"]').fill(PASSWORD);
  await page.locator('form button[type="submit"]').first().click();
  await page.waitForTimeout(3000);
  required(!page.url().includes('/login'), 'Preserved account login failed.');
}

async function capture(page, viewport, name, report) {
  const overflow = await page.evaluate(() => Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth));
  const csp = await page.evaluate(() => window.__cspViolations || []);
  const file = path.join(OUT, `phase2-preserved-ux-${viewport}-${name}.png`);
  await page.screenshot({ path: file });
  const url = new URL(page.url());
  const sanitizedUrl = `${url.origin}${url.pathname.replace(/[0-9a-f]{8}-[0-9a-f-]{27,}/gi, '{tenant}')}`;
  report.pages.push({ viewport, name, url: sanitizedUrl, overflow, csp, screenshot: path.relative(ROOT, file) });
  if (overflow) report.issues.push(`${viewport}/${name}: horizontal overflow ${overflow}px`);
  if (csp.length) report.issues.push(`${viewport}/${name}: CSP violations ${csp.length}`);
}

async function openLocationMenu(page, row) {
  await row.getByRole('button', { name: /Location actions for/ }).click();
  await page.getByRole('menu').waitFor({ state: 'visible' });
}

async function main() {
  required(EMAIL && PASSWORD, 'Preserved account credentials missing.');

  fs.mkdirSync(OUT, { recursive: true });
  fs.mkdirSync(EVIDENCE, { recursive: true });

  const report = { pages: [], interactions: [], consoleErrors: [], pageErrors: [], issues: [] };
  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  await context.addInitScript(() => {
    window.__cspViolations = [];
    document.addEventListener('securitypolicyviolation', (event) => {
      window.__cspViolations.push(`${event.violatedDirective}: ${event.blockedURI}`);
    });
  });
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

  for (const [label, width, height] of VIEWPORTS) {
    await page.setViewportSize({ width, height });
    await page.goto(dashboard, { waitUntil: 'networkidle' });
    required(((await page.textContent('body')) || '').includes('Harbor & Bean Coffee Co.'), 'Existing connected location missing.');
    await capture(page, label, 'locations', report);

    await page.getByRole('button', { name: 'Add location' }).click();
    await page.waitForURL('**/onboarding/location', { timeout: 30000 });
    await capture(page, label, 'connect-google', report);
    const connectCopy = (await page.textContent('body')) || '';
    required(connectCopy.includes('Connect your Google Business Profile'), 'Connect step missing.');
    required(connectCopy.includes('Step 1 of 2'), 'Step indicator missing.');
    required(!connectCopy.includes("I've finished signing in"), 'Premature manual connection check is visible.');

    await page.getByText('Finish later', { exact: true }).first().click();
    await page.waitForURL(dashboard, { timeout: 30000 });
    required(((await page.textContent('body')) || '').includes('Setup in progress'), 'Finish later did not preserve setup.');

    await page.getByRole('button', { name: 'Continue setup' }).click();
    await page.waitForURL('**/onboarding/location', { timeout: 30000 });
    await page.getByRole('button', { name: 'Setup options' }).click();
    await page.getByRole('menuitem', { name: 'Cancel setup' }).click();
    const cancelDialog = page.locator('.fi-modal-window:visible');
    await cancelDialog.waitFor({ state: 'visible' });
    required(((await cancelDialog.textContent()) || '').includes('keeps your Greplio workspace'), 'Cancel explanation missing.');
    await cancelDialog.getByText('Cancel', { exact: true }).click();
    required(((await page.textContent('body')) || '').includes('Connect your Google Business Profile'), 'Dismissing cancel lost setup.');

    await page.getByRole('button', { name: 'Setup options' }).click();
    await page.getByRole('menuitem', { name: 'Cancel setup' }).click();
    const finalCancelDialog = page.locator('.fi-modal-window:visible');
    await finalCancelDialog.waitFor({ state: 'visible' });
    await finalCancelDialog.locator('button[type="submit"]').click();
    await page.waitForURL(dashboard, { timeout: 30000 });
    required(!((await page.textContent('body')) || '').includes('Setup in progress'), 'Confirmed cancel left pending setup.');

    const connectedRow = page.locator('li').filter({ hasText: 'Harbor & Bean Coffee Co.' });
    required(await connectedRow.count(), 'Connected location row missing.');
    await openLocationMenu(page, connectedRow);
    const menuText = (await page.getByRole('menu').textContent()) || '';
    for (const action of ['Manage access', 'Reconnect Google', 'Disconnect Google', 'Remove location']) {
      required(menuText.includes(action), `Missing ${action} action.`);
    }
    await capture(page, label, 'location-actions', report);

    await page.keyboard.press('Escape');
    await openLocationMenu(page, connectedRow);
    await page.getByRole('menuitem', { name: 'Disconnect Google' }).click();
    const disconnectDialog = page.locator('.fi-modal-window:visible');
    await disconnectDialog.waitFor({ state: 'visible' });
    required(((await disconnectDialog.textContent()) || '').includes('does not delete the public Google Business Profile'), 'Disconnect boundary missing.');
    await disconnectDialog.getByText('Cancel', { exact: true }).click();

    await openLocationMenu(page, connectedRow);
    await page.getByRole('menuitem', { name: 'Remove location' }).click();
    const removeDialog = page.locator('.fi-modal-window:visible');
    await removeDialog.waitFor({ state: 'visible' });
    required(((await removeDialog.textContent()) || '').includes('does not delete its public Google Business Profile'), 'Removal boundary missing.');
    await removeDialog.getByText('Cancel', { exact: true }).click();

    report.interactions.push({
      viewport: label,
      result: 'add location start, finish later, resume, cancel, contextual actions and destructive confirmations',
    });
  }

  await browser.close();
  report.generatedAt = new Date().toISOString();
  report.summary = {
    pages: report.pages.length,
    interactions: report.interactions.length,
    maxOverflow: Math.max(0, ...report.pages.map((entry) => entry.overflow)),
    consoleErrors: report.consoleErrors.length,
    pageErrors: report.pageErrors.length,
  };

  fs.writeFileSync(
    path.join(EVIDENCE, 'phase2-preserved-ux-audit.json'),
    JSON.stringify(report, null, 2),
  );
  console.log(JSON.stringify({ ...report.summary, issues: report.issues }, null, 2));

  if (report.issues.length || report.consoleErrors.length || report.pageErrors.length) {
    process.exit(2);
  }
}

main().catch((error) => {
  console.error('PRESERVED_UX_AUDIT_FAILED:', String(error.message || error));
  process.exit(1);
});
