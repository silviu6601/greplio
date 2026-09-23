// Step 38A — read-only capture of the Customer Issues business-problem manager.
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright-core';
import { PROJECT_ROOT, SCREENSHOTS_DIR, ensureDirs, qaCredentials, screenshot } from './common.mjs';

const BASE = 'https://dev.greplio.com';
const TENANT = '49d2c5a6-157a-406a-a547-84cc376fd2c8';
const ROOT = `${BASE}/dashboard/${TENANT}`;
const RUN_DIR = path.join(SCREENSHOTS_DIR, `customer-issues-step38a-${new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '')}`);
const OUT = path.join(PROJECT_ROOT, 'storage', 'app', 'greplio', 'dashboard', 'screenshots');

ensureDirs();
fs.mkdirSync(RUN_DIR, { recursive: true, mode: 0o700 });
fs.mkdirSync(OUT, { recursive: true });

const result = { runDir: RUN_DIR, checks: {}, consoleErrors: [], screenshots: [], texts: {} };

async function settle(page) {
  await page.waitForLoadState('networkidle', { timeout: 45000 }).catch(() => {});
  await page.waitForTimeout(1000);
}
async function body(page) { return (await page.locator('body').innerText()).replace(/[ \t]+/g, ' '); }
async function overflow(page) { return page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth); }
async function save(page, name) {
  const shot = await screenshot(page, RUN_DIR, name);
  fs.copyFileSync(shot, path.join(OUT, name));
  result.screenshots.push(shot);
}
async function login(browser, viewport) {
  const c = qaCredentials();
  const context = await browser.newContext({ viewport });
  const page = await context.newPage();
  page.on('console', (m) => { if (m.type() === 'error') result.consoleErrors.push(m.text().slice(0, 200)); });
  await page.goto(c.loginUrl, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.waitForTimeout(1200);
  await page.locator('input[type=email]').first().fill(c.email);
  await page.locator('input[type=password]').first().fill(c.password);
  await page.locator('form button[type=submit]').first().click();
  await page.waitForURL('**/dashboard/**', { timeout: 60000 }).catch(() => {});
  await page.waitForTimeout(2200);
  return { context, page };
}

const browser = await chromium.launch({ headless: true });
try {
  const s = await login(browser, { width: 1440, height: 1000 });
  await s.page.goto(`${ROOT}/customer-issues`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await settle(s.page);
  let text = await body(s.page);
  result.texts.board = text.slice(0, 2000);
  result.rows = await s.page.locator('table tbody tr').count();
  result.checks.problem_board_columns = ['Problem', 'Location', 'Pattern', 'What Greplio found', 'Next step', 'Status'].every((l) => text.includes(l));
  result.checks.tabs_present = ['Needs attention', 'Watching', 'Resolved'].every((l) => text.includes(l));
  result.checks.grouped_labels = /(Wait time|Reservation|Staff behaviour|Food or product|Billing|Discrimination)/.test(text);
  result.checks.no_horizontal_overflow = (await overflow(s.page)) <= 2;
  await save(s.page, '21-step38a-customer-issues-desktop.png');

  await s.page.getByRole('button', { name: /Review issue/i }).first().click({ timeout: 15000 }).catch(() => {});
  await s.page.waitForTimeout(1500);
  text = await body(s.page);
  result.checks.drawer_sections = ['What happened', 'Pattern', 'What Greplio recommends', 'Evidence'].every((l) => text.includes(l));
  result.checks.drawer_no_internal_json = ! /primary_issue_code|analysis_id|predicate/i.test(text);
  await save(s.page, '22-step38a-problem-drawer.png');
  await s.page.keyboard.press('Escape').catch(() => {});

  for (const [label, vp, file] of [['tablet', { width: 834, height: 1112 }, '23-step38a-tablet.png'], ['mobile', { width: 390, height: 844 }, '24-step38a-mobile.png']]) {
    const session = await login(browser, vp);
    await session.page.goto(`${ROOT}/customer-issues`, { waitUntil: 'domcontentloaded', timeout: 60000 });
    await settle(session.page);
    result.checks[`${label}_no_overflow`] = (await overflow(session.page)) <= 2;
    await save(session.page, file);
    await session.context.close();
  }

  result.checks.no_console_errors = result.consoleErrors.length === 0;
  result.failedChecks = Object.entries(result.checks).filter(([, ok]) => !ok).map(([k]) => k);
  result.passed = result.failedChecks.length === 0;
  await s.context.close();
} finally {
  await browser.close();
}
console.log(JSON.stringify(result));
