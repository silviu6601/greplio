/**
 * First-location browser audit for the direct Google custom UI flow.
 *
 * Uses a disposable QA user/workspace, verifies the merged welcome screen and
 * direct primary action at 320/390/768/1440, then cancels each pending setup.
 * No Google consent is submitted.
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

const BASE = (process.env.PLAYWRIGHT_BASE_URL || envValue('PLAYWRIGHT_BASE_URL') || 'https://dev.greplio.com')
  .replace(/\/login\/?$/, '')
  .replace(/\/$/, '');
const FIXTURE_FILE = process.env.CUSTOM_OAUTH_QA_FILE;
const FIXTURE = FIXTURE_FILE && fs.existsSync(FIXTURE_FILE)
  ? JSON.parse(fs.readFileSync(FIXTURE_FILE, 'utf8'))
  : {};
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
  await page.locator('input[name="email"]').fill(FIXTURE.email);
  await page.locator('input[name="password"]').fill(FIXTURE.password);
  await page.locator('form button[type="submit"]').first().click();
  await page.waitForTimeout(3000);
  required(!page.url().includes('/login'), 'QA user login failed.');
}

async function capture(page, viewport, name, report) {
  const overflow = await page.evaluate(() => Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth));
  const csp = await page.evaluate(() => window.__cspViolations || []);
  const file = path.join(OUT, `custom-oauth-${viewport}-${name}.png`);
  await page.screenshot({ path: file });
  const url = new URL(page.url());
  const sanitizedUrl = `${url.origin}${url.pathname.replace(/[0-9a-f]{8}-[0-9a-f-]{27,}/gi, '{tenant}')}`;
  report.pages.push({ viewport, name, url: sanitizedUrl, overflow, csp, screenshot: path.relative(ROOT, file) });
  if (overflow) report.issues.push(`${viewport}/${name}: horizontal overflow ${overflow}px`);
  if (csp.length) report.issues.push(`${viewport}/${name}: CSP violations ${csp.length}`);
}

async function cancelPendingSetup(page, dashboard) {
  await page.getByRole('button', { name: 'Manage setup' }).click();
  await page.getByRole('menuitem', { name: 'Cancel setup' }).click();
  const dialog = page.locator('.fi-modal-window:visible');
  await dialog.waitFor({ state: 'visible' });
  await dialog.locator('button[type="submit"]').click();
  await page.waitForURL(dashboard, { timeout: 30000 });
}

async function main() {
  required(FIXTURE.email && FIXTURE.password && FIXTURE.tenant, 'Disposable QA fixture is missing.');
  fs.mkdirSync(OUT, { recursive: true });
  fs.mkdirSync(EVIDENCE, { recursive: true });

  const report = { pages: [], directOAuthHosts: [], interactions: [], consoleErrors: [], pageErrors: [], issues: [] };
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
  const dashboard = `${BASE}/dashboard/${FIXTURE.tenant}/dashboard`;
  const onboarding = `${BASE}/dashboard/${FIXTURE.tenant}/onboarding/location`;

  for (const [label, width, height] of VIEWPORTS) {
    await page.setViewportSize({ width, height });
    await page.goto(dashboard, { waitUntil: 'networkidle' });

    const welcome = (await page.textContent('body')) || '';
    required(welcome.includes('Welcome to Greplio!'), 'Welcome heading missing.');
    required(welcome.includes("I'm your AI growth manager for Google Business Profile."), 'Manager intro missing.');
    required(welcome.includes('Connect the Google account you use to manage your business.'), 'Connection instructions missing.');
    required(welcome.includes('bundle.social'), 'Provider transparency copy missing.');
    required(!welcome.includes('Step 1 of 2'), 'Unnecessary step indicator is visible.');
    const primary = page.getByRole('button', { name: 'Connect Google Business Profile' });
    const primaryGeometry = await primary.evaluate((element) => {
      const rect = element.getBoundingClientRect();
      return { top: rect.top, bottom: rect.bottom, height: rect.height, viewportHeight: window.innerHeight };
    });
    if (primaryGeometry.top < 0 || primaryGeometry.bottom > primaryGeometry.viewportHeight || primaryGeometry.height < 44) {
      report.issues.push(`${label}/welcome: primary action is not visible without scrolling or is below 44px`);
    }
    await capture(page, label, 'welcome', report);

    await primary.click();
    await page.waitForTimeout(5000);
    const destination = new URL(page.url());
    required(destination.host === 'accounts.google.com', `Direct Google OAuth did not start: ${destination.host}`);
    report.directOAuthHosts.push(destination.host);
    report.consoleErrors.length = 0;
    report.pageErrors.length = 0;

    await page.goto(onboarding, { waitUntil: 'networkidle' });
    const recovery = (await page.textContent('body')) || '';
    required(recovery.includes('Connect Google Business Profile'), 'Connection recovery screen missing.');
    required(recovery.includes('bundle.social'), 'Recovery provider transparency missing.');
    await capture(page, label, 'recovery', report);
    await cancelPendingSetup(page, dashboard);

    await page.reload({ waitUntil: 'networkidle' });
    required(((await page.textContent('body')) || '').includes('Connect Google Business Profile'), 'Welcome state was not restored.');
    report.interactions.push({
      viewport: label,
      action: 'first location direct OAuth',
      result: 'welcome action redirected to accounts.google.com; recovery and cancel restored the welcome state',
    });
  }

  await browser.close();
  report.generatedAt = new Date().toISOString();
  report.summary = {
    pages: report.pages.length,
    interactions: report.interactions.length,
    directOAuthHosts: report.directOAuthHosts.length,
    maxOverflow: Math.max(0, ...report.pages.map((entry) => entry.overflow)),
    consoleErrors: report.consoleErrors.length,
    pageErrors: report.pageErrors.length,
  };

  fs.writeFileSync(
    path.join(EVIDENCE, 'custom-oauth-first-location-audit.json'),
    JSON.stringify(report, null, 2),
  );
  console.log(JSON.stringify({ ...report.summary, issues: report.issues }, null, 2));

  if (report.issues.length || report.consoleErrors.length || report.pageErrors.length) {
    process.exit(2);
  }
}

main().catch((error) => {
  console.error('CUSTOM_OAUTH_FIRST_LOCATION_AUDIT_FAILED:', String(error.message || error));
  process.exit(1);
});
