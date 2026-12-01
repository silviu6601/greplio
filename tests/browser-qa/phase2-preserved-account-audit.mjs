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

const BASE = (process.env.PLAYWRIGHT_BASE_URL || envValue('PLAYWRIGHT_BASE_URL') || 'https://dev.greplio.com')
  .replace(/\/login\/?$/, '')
  .replace(/\/$/, '');
const MODE = process.env.PRESERVED_AUDIT_MODE || 'empty';
const FIXTURE = JSON.parse(process.env.PRESERVED_AUDIT_FIXTURE || '{}');
const QA_FIXTURE_FILE = process.env.DESIGN_QA_FILE;
const QA_FIXTURES = QA_FIXTURE_FILE && fs.existsSync(QA_FIXTURE_FILE)
  ? JSON.parse(fs.readFileSync(QA_FIXTURE_FILE, 'utf8'))
  : {};
const required = (condition, message) => {
  if (!condition) throw new Error(message);
};

async function login(page) {
  const email = process.env.PRESERVED_AUDIT_EMAIL || QA_FIXTURES.preserved?.email || envValue('PLAYWRIGHT_EMAIL');
  const password = process.env.PRESERVED_AUDIT_PASSWORD || QA_FIXTURES.preserved?.password || envValue('PLAYWRIGHT_PASSWORD');
  required(email && password, 'Preserved account credentials missing.');

  await page.context().clearCookies();
  await page.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.locator('input[name="email"]').fill(email);
  await page.locator('input[name="password"]').fill(password);
  await page.locator('form button[type="submit"]').first().click();
  await page.waitForTimeout(2500);
  required(!page.url().includes('/login'), 'Preserved account login failed.');
}

async function main() {
  fs.mkdirSync(OUT, { recursive: true });
  fs.mkdirSync(EVIDENCE, { recursive: true });

  const report = { mode: MODE, pages: [], interactions: [], consoleErrors: [], pageErrors: [], issues: [] };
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

  const capture = async (name) => {
    const file = path.join(OUT, `phase2-preserved-${MODE}-${name}.png`);
    const overflow = await page.evaluate(() => Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth));
    const csp = await page.evaluate(() => window.__cspViolations || []);
    await page.screenshot({ path: file, fullPage: false });
    report.pages.push({ name, url: page.url(), overflow, csp, screenshot: path.relative(ROOT, file) });
    if (overflow) report.issues.push(`${name}: horizontal overflow ${overflow}px`);
    if (csp.length) report.issues.push(`${name}: CSP violations ${csp.length}`);
  };

  await login(page);
  await page.goto(`${BASE}/dashboard`, { waitUntil: 'networkidle' });
  const tenantUuid = page.url().match(/\/dashboard\/([0-9a-f-]{36})\//i)?.[1];
  required(tenantUuid, 'Could not resolve the preserved account workspace.');
  const dashboard = `${BASE}/dashboard/${tenantUuid}/dashboard`;

  if (MODE === 'empty') {
    let body = (await page.textContent('body')) || '';

    if (!body.includes('Connect Google Business Profile') && body.includes('Setup in progress')) {
      await page.getByRole('button', { name: 'Continue setup' }).click();
      await page.waitForURL('**/onboarding/location', { timeout: 30000 });
      await page.waitForLoadState('networkidle');
      await page.getByRole('button', { name: 'Manage setup' }).click();
      await page.getByRole('menuitem', { name: 'Cancel setup' }).click();
      const startupDialog = page.locator('.fi-modal-window:visible');
      await startupDialog.waitFor({ state: 'visible' });
      await startupDialog.locator('button[type="submit"]').click();
      await page.waitForURL(dashboard, { timeout: 30000 });
      await page.waitForLoadState('networkidle');
      body = (await page.textContent('body')) || '';
    }

    required(body.includes('Connect Google Business Profile'), 'Preserved owner does not see the direct Google connection action.');
    await capture('welcome-1440');
    await page.setViewportSize({ width: 390, height: 844 });
    await capture('welcome-390');
    await page.setViewportSize({ width: 1440, height: 1000 });

    await page.getByRole('button', { name: 'Connect Google Business Profile' }).click();
    await page.waitForTimeout(5000);
    required(new URL(page.url()).host === 'accounts.google.com', 'Direct Google authorization did not open.');
    await page.goto(`${BASE}/dashboard/${tenantUuid}/onboarding/location`, { waitUntil: 'networkidle' });
    required(((await page.textContent('body')) || '').includes('Connect Google Business Profile'), 'Connection recovery screen did not open.');
    await capture('onboarding-1440');
    await page.setViewportSize({ width: 390, height: 844 });
    await capture('onboarding-390');
    await page.setViewportSize({ width: 1440, height: 1000 });
    report.interactions.push({ action: 'preserved owner add location', result: 'direct Google authorization opened; recovery screen verified' });

    await page.getByText('Finish later', { exact: true }).first().click();
    await page.waitForURL(dashboard, { timeout: 30000 });
    await page.waitForLoadState('networkidle');
    const pendingBody = (await page.textContent('body')) || '';
    required(pendingBody.includes('Setup in progress'), 'Preserved owner onboarding was not retained.');
    await capture('pending-1440');

    await page.getByRole('button', { name: 'Continue setup' }).click();
    await page.waitForURL('**/onboarding/location', { timeout: 30000 });
    await page.waitForLoadState('networkidle');
    report.interactions.push({ action: 'preserved owner resume onboarding', result: 'same setup reopened' });

    await page.getByRole('button', { name: 'Manage setup' }).click();
    await page.getByRole('menuitem', { name: 'Cancel setup' }).click();
    const dialog = page.locator('.fi-modal-window:visible');
    await dialog.waitFor({ state: 'visible' });
    required(((await dialog.textContent()) || '').includes('keeps your Greplio workspace'), 'Cancellation confirmation copy missing.');
    await dialog.getByText('Cancel', { exact: true }).click();
    required(((await page.textContent('body')) || '').includes('Connect Google Business Profile'), 'Canceling the confirmation closed the setup.');
    report.interactions.push({ action: 'cancel setup confirmation dismissal', result: 'setup preserved' });

    await page.getByRole('button', { name: 'Manage setup' }).click();
    await page.getByRole('menuitem', { name: 'Cancel setup' }).click();
    const finalCancelDialog = page.locator('.fi-modal-window:visible');
    await finalCancelDialog.waitFor({ state: 'visible' });
    await finalCancelDialog.locator('button[type="submit"]').click();
    await page.waitForURL(dashboard, { timeout: 30000 });
    await page.waitForLoadState('networkidle');
    required(((await page.textContent('body')) || '').includes('Connect Google Business Profile'), 'Final empty owner state is incorrect.');
    await capture('welcome-restored-1440');
    report.interactions.push({ action: 'preserved owner cancel onboarding', result: 'empty welcome restored' });
  } else if (MODE === 'manage') {
    required(FIXTURE.connected && FIXTURE.remove, 'Management fixtures missing.');
    const body = (await page.textContent('body')) || '';
    required(body.includes(FIXTURE.connected) && body.includes(FIXTURE.remove), 'Preserved owner cannot see all workspace locations.');
    await capture('locations-1440');
    await page.setViewportSize({ width: 390, height: 844 });
    await capture('locations-390');
    await page.setViewportSize({ width: 1440, height: 1000 });

    required(await page.getByRole('link', { name: /Connect Google/ }).count(), 'Connect Google action missing.');

    const connectedActionsRow = page.locator('li').filter({ hasText: FIXTURE.connected });
    await connectedActionsRow.getByRole('button', { name: /Manage location/ }).click();
    const connectedMenu = (await page.getByRole('menu').textContent()) || '';

    for (const label of ['Manage access', 'Disconnect Google', 'Remove location']) {
      required(connectedMenu.includes(label), `${label} action missing for preserved owner.`);
    }
    await page.keyboard.press('Escape');
    report.interactions.push({ action: 'preserved owner management actions', result: 'connect, access, remove and disconnect visible with icons' });

    await page.goto(`${BASE}/dashboard/${tenantUuid}/users`, { waitUntil: 'networkidle' });
    required(!page.url().includes('/login'), 'Preserved owner cannot open workspace users.');
    await page.goto(`${BASE}/dashboard/${tenantUuid}/tenant-settings`, { waitUntil: 'networkidle' });
    required(!page.url().includes('/login'), 'Preserved owner cannot open workspace settings.');
    report.interactions.push({ action: 'workspace administration access', result: 'users and settings pages accessible' });

    await page.goto(dashboard, { waitUntil: 'networkidle' });
    const connectedRow = page.locator('li').filter({ hasText: FIXTURE.connected });
    await connectedRow.getByRole('button', { name: /Manage location/ }).click();
    await page.getByRole('menuitem', { name: 'Disconnect Google' }).click();
    const disconnectDialog = page.locator('.fi-modal-window:visible');
    await disconnectDialog.waitFor({ state: 'visible' });
    await disconnectDialog.locator('button[type="submit"]').click();
    await page.waitForTimeout(800);
    required(((await connectedRow.textContent()) || '').includes('Not connected yet'), 'Google disconnect state did not render.');
    report.interactions.push({ action: 'preserved owner disconnect Google', result: 'location retained as not connected' });

    const removeRow = page.locator('li').filter({ hasText: FIXTURE.remove });
    await removeRow.getByRole('button', { name: /Manage location/ }).click();
    await page.getByRole('menuitem', { name: 'Remove location' }).click();
    const removeDialog = page.locator('.fi-modal-window:visible');
    await removeDialog.waitFor({ state: 'visible' });
    await capture('remove-confirmation-1440');
    required(((await removeDialog.textContent()) || '').includes('does not delete its public Google Business Profile'), 'Removal copy does not explain the public profile boundary.');
    await removeDialog.getByText('Cancel', { exact: true }).click();
    required(((await page.textContent('body')) || '').includes(FIXTURE.remove), 'Canceling removal deleted the location.');
    report.interactions.push({ action: 'preserved owner cancel removal', result: 'location preserved' });

    await removeRow.getByRole('button', { name: /Manage location/ }).click();
    await page.getByRole('menuitem', { name: 'Remove location' }).click();
    const removeConfirmDialog = page.locator('.fi-modal-window:visible');
    await removeConfirmDialog.waitFor({ state: 'visible' });
    await removeConfirmDialog.locator('button[type="submit"]').click();
    await page.waitForTimeout(800);

    const connectedRemoveRow = page.locator('li').filter({ hasText: FIXTURE.connected });
    await connectedRemoveRow.getByRole('button', { name: /Manage location/ }).click();
    await page.getByRole('menuitem', { name: 'Remove location' }).click();
    const connectedRemoveDialog = page.locator('.fi-modal-window:visible');
    await connectedRemoveDialog.waitFor({ state: 'visible' });
    await connectedRemoveDialog.locator('button[type="submit"]').click();
    await page.waitForTimeout(800);

    required(((await page.textContent('body')) || '').includes('Connect Google Business Profile'), 'Empty owner welcome was not restored after removing all locations.');
    await capture('welcome-restored-1440');
    report.interactions.push({ action: 'preserved owner remove all locations', result: 'empty add-location state restored' });
  } else {
    throw new Error(`Unknown preserved audit mode: ${MODE}`);
  }

  await browser.close();
  report.summary = {
    pages: report.pages.length,
    interactions: report.interactions.length,
    consoleErrors: report.consoleErrors.length,
    pageErrors: report.pageErrors.length,
    maxOverflow: Math.max(0, ...report.pages.map((entry) => entry.overflow)),
  };

  const reportFile = path.join(EVIDENCE, `phase2-preserved-${MODE}-audit.json`);
  fs.writeFileSync(reportFile, JSON.stringify(report, null, 2));
  console.log(JSON.stringify({ report: path.relative(ROOT, reportFile), ...report.summary, issues: report.issues }, null, 2));
  if (report.issues.length || report.consoleErrors.length || report.pageErrors.length) process.exit(2);
}

main().catch((error) => {
  console.error('PRESERVED_AUDIT_FAILED:', String(error.message || error));
  process.exit(1);
});
