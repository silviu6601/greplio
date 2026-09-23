// Step 36A — read-only capture and assessment of the CURRENT dashboard before
// any productionization. Saves screenshots for the forensic artifact.
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright-core';
import { PROJECT_ROOT, SCREENSHOTS_DIR, ensureDirs, qaCredentials, screenshot } from './common.mjs';

const BASE = 'https://dev.greplio.com';
const TENANT_UUID = '49d2c5a6-157a-406a-a547-84cc376fd2c8';
const DASHBOARD = `${BASE}/dashboard/${TENANT_UUID}`;
const ARTIFACT_DIR = path.join(PROJECT_ROOT, 'storage', 'app', 'greplio', 'dashboard', 'screenshots');
const RUN_DIR = path.join(SCREENSHOTS_DIR, `dashboard-step36a-${new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '')}`);

ensureDirs();
fs.mkdirSync(RUN_DIR, { recursive: true, mode: 0o700 });
fs.mkdirSync(ARTIFACT_DIR, { recursive: true });

const result = { runDir: RUN_DIR, checks: {}, widgets: [], consoleErrors: [], screenshots: [], notes: [] };

async function settle(page) {
  await page.waitForLoadState('networkidle', { timeout: 45000 }).catch(() => {});
  await page.waitForTimeout(1200);
}

async function login(browser, viewport) {
  const credentials = qaCredentials();
  const context = await browser.newContext({ viewport });
  const page = await context.newPage();

  page.on('console', (msg) => {
    if (msg.type() === 'error') result.consoleErrors.push(msg.text().slice(0, 200));
  });

  await page.goto(credentials.loginUrl, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.waitForTimeout(1200);
  await page.locator('input[type="email"], input[name="email"]').first().fill(credentials.email);
  await page.locator('input[type="password"]').first().fill(credentials.password);
  await page.locator('form button[type="submit"]').first().click();
  await page.waitForURL('**/dashboard/**', { timeout: 60000 }).catch(() => {});
  await page.waitForTimeout(2000);

  return { context, page };
}

async function save(page, name) {
  const shot = await screenshot(page, RUN_DIR, name);
  fs.copyFileSync(shot, path.join(ARTIFACT_DIR, name));
  result.screenshots.push(shot);
}

const browser = await chromium.launch({ headless: true });

try {
  // Desktop assessment
  const desktop = await login(browser, { width: 1440, height: 1000 });
  await desktop.page.goto(DASHBOARD, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await settle(desktop.page);

  result.widgets = await desktop.page.evaluate(() => {
    return [...document.querySelectorAll('.fi-wi-widget, [class*="fi-wi"]')]
      .map((node) => (node.innerText || '').split('\n').map((line) => line.trim()).filter(Boolean).slice(0, 2).join(' — '))
      .filter(Boolean)
      .slice(0, 20);
  });
  result.widgetCount = result.widgets.length;

  result.pageMetrics = await desktop.page.evaluate(() => ({
    scrollHeight: document.documentElement.scrollHeight,
    viewportHeight: window.innerHeight,
    scrollDepthScreens: Math.round((document.documentElement.scrollHeight / window.innerHeight) * 10) / 10,
  }));

  const bodyText = (await desktop.page.locator('body').innerText()).replace(/[ \t]+/g, ' ');
  result.bodyExcerpt = bodyText.slice(0, 1500);
  result.checks.needs_me_wording_present = /needs (you|attention)|Needs your attention/i.test(bodyText);
  result.checks.prepared_wording_present = /ready for you|prepared/i.test(bodyText);
  result.checks.change_wording_present = /what changed|changed/i.test(bodyText);
  result.checks.no_numeric_health_score = ! /\bhealth score\b/i.test(bodyText);
  await save(desktop.page, '01-current-dashboard-desktop.png');
  await desktop.context.close();

  for (const [name, viewport, file] of [
    ['tablet', { width: 834, height: 1112 }, '02-current-dashboard-tablet.png'],
    ['mobile', { width: 390, height: 844 }, '03-current-dashboard-mobile.png'],
  ]) {
    const session = await login(browser, viewport);
    await session.page.goto(DASHBOARD, { waitUntil: 'domcontentloaded', timeout: 60000 });
    await settle(session.page);

    const overflow = await session.page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    result.checks[`${name}_no_horizontal_overflow`] = overflow <= 2;
    await save(session.page, file);
    await session.context.close();
  }

  result.checks.no_console_errors = result.consoleErrors.length === 0;
  result.failedChecks = Object.entries(result.checks).filter(([, passed]) => !passed).map(([name]) => name);
  result.passed = result.failedChecks.length === 0;
} finally {
  await browser.close();
}

console.log(JSON.stringify(result));
