// Step 37C.1 — read-only audit of the mobile notification truth fix.
// No writes, no test notifications, no provider calls.
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright-core';
import { SCREENSHOTS_DIR, ensureDirs, qaCredentials, screenshot } from './common.mjs';

const BASE = 'https://dev.greplio.com';
const TENANT_UUID = '49d2c5a6-157a-406a-a547-84cc376fd2c8';
const ROOT = `${BASE}/dashboard/${TENANT_UUID}`;
const RUN_DIR = path.join(SCREENSHOTS_DIR, `team-step37c1-${new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '')}`);
const RAW_SLUG = /\b(new_review_detected|risky_review_detected|reply_draft_needs_approval|reputation_risk|human_approval_required|connection_or_setup|system_or_account)\b/;

ensureDirs();
fs.mkdirSync(RUN_DIR, { recursive: true, mode: 0o700 });

const result = { runDir: RUN_DIR, checks: {}, consoleErrors: [], screenshots: [], texts: {} };

function attach(page) {
  page.on('console', (msg) => {
    if (msg.type() === 'error') result.consoleErrors.push(msg.text().slice(0, 200));
  });
}

async function settle(page) {
  await page.waitForLoadState('networkidle', { timeout: 45000 }).catch(() => {});
  await page.waitForTimeout(900);
}

async function text(page) {
  return (await page.locator('body').innerText()).replace(/[ \t]+/g, ' ');
}

async function overflow(page) {
  return page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
}

async function login(browser) {
  const credentials = qaCredentials();
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  const page = await context.newPage();

  await page.goto(credentials.loginUrl, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.waitForTimeout(1200);
  await page.locator('input[type="email"], input[name="email"]').first().fill(credentials.email);
  await page.locator('input[type="password"]').first().fill(credentials.password);
  await page.locator('form button[type="submit"]').first().click();
  await page.waitForURL('**/dashboard/**', { timeout: 60000 }).catch(() => {});
  await page.waitForTimeout(2500);

  return { context, page };
}

const browser = await chromium.launch({ headless: true });
const { context, page } = await login(browser);
attach(page);

try {
  await page.goto(`${ROOT}/alert-notification-preferences`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await settle(page);

  let body = await text(page);
  result.texts.top = body.slice(0, 2500);
  result.screenshots.push(await screenshot(page, RUN_DIR, '01-notifications-top.png'));

  // Delivery channels card — Mobile must state the person's real state.
  const card = body.match(/Mobile \(your device\)\s*([A-Za-z ]+)/);
  result.mobileCardState = card ? card[1].trim() : null;
  result.screenshots.push(await screenshot(page, RUN_DIR, '02-delivery-channels.png'));

  // Mobile section status sentence (rendered by JS from /ntfy/state).
  let mobileStatus = await page.locator('#greplio-mobile-status').first().innerText().catch(() => null);
  for (let poll = 0; poll < 12 && (mobileStatus === null || /Checking connection/i.test(mobileStatus)); poll++) {
    await page.waitForTimeout(1000);
    mobileStatus = await page.locator('#greplio-mobile-status').first().innerText().catch(() => null);
  }
  result.mobileSectionStatus = mobileStatus;
  result.checks.mobile_states_agree = (result.mobileCardState === 'Connected' && /Connected/.test(mobileStatus ?? ''))
    || (result.mobileCardState === 'Ready to connect' && /Ready to connect/.test(mobileStatus ?? ''))
    || (result.mobileCardState === 'Not available' && /not available/i.test(mobileStatus ?? ''));
  result.checks.mobile_scope_labelled = /Your own device/.test(body) && /personal mobile connection, not a workspace default/.test(body);
  result.checks.mobile_no_contradiction = ! (/Ready to connect/.test(body) && /Mobile app connected/.test(mobileStatus ?? ''));

  // Mobile categories: exactly the five canonical ones, once each.
  const labels = (await page.locator('#greplio-mobile-category-list label').allInnerTexts().catch(() => []))
    .map((label) => label.trim());
  result.mobileCategories = labels;
  const expected = ['Needs my approval', 'Customer problems', 'Google profile', 'Operations', 'Reports'];
  result.checks.mobile_categories = labels.length === expected.length
    && expected.every((label) => labels.includes(label))
    && new Set(labels).size === labels.length;
  result.screenshots.push(await screenshot(page, RUN_DIR, '03-mobile-categories.png'));

  // Subject selector defaults to the signed-in person.
  result.subject = await page.locator('#notification-matrix-member').inputValue().catch(() => null);
  result.subjectLabel = await page.locator('#notification-matrix-member option:checked').innerText().catch(() => null);
  result.checks.subject_is_person_by_default = (result.subjectLabel ?? '').trim() !== '' && (result.subjectLabel ?? '').trim() !== 'Workspace defaults';
  result.screenshots.push(await screenshot(page, RUN_DIR, '04-subject-selector.png'));

  // Category states must match between matrix column and mobile checkboxes for the same subject.
  const matrixMobileStates = await page.evaluate(() => {
    const rows = [...document.querySelectorAll('table tbody tr')];
    return rows.map((row) => {
      const cells = [...row.querySelectorAll('td')];
      const name = (cells[0]?.innerText || '').trim().split('\n')[0];
      const mobileButton = cells[3]?.querySelector('button');
      const on = mobileButton ? /bg-teal-600/.test(mobileButton.className) : null;
      return { name, on };
    }).filter((row) => row.name);
  });
  result.matrixMobileStates = matrixMobileStates;

  const mobileStates = await page.evaluate(() => {
    return [...document.querySelectorAll('#greplio-mobile-category-list label')].map((label) => ({
      name: (label.textContent || '').replace(/\s+/g, ' ').trim(),
      on: label.querySelector('input')?.checked ?? null,
    }));
  });
  result.mobileStates = mobileStates;

  const mismatch = matrixMobileStates.filter((row) => {
    const other = mobileStates.find((state) => row.name === state.name);
    return other ? row.on !== other.on : false;
  });
  result.categoryMismatches = mismatch;
  result.checks.category_states_match = mismatch.length === 0;

  // Test action truth: only offered when a destination exists.
  const testVisible = await page.locator('#greplio-mobile-test').isVisible().catch(() => false);
  result.mobileTestVisible = testVisible;
  result.checks.test_action_matches_connection = testVisible === (result.mobileCardState === 'Connected');

  // Browser notification state still resolves.
  let browserState = await page.locator('#greplio-browser-state').first().innerText().catch(() => null);
  for (let poll = 0; poll < 12 && (browserState === null || /Checking this device/i.test(browserState)); poll++) {
    await page.waitForTimeout(1000);
    browserState = await page.locator('#greplio-browser-state').first().innerText().catch(() => null);
  }
  result.browserNotificationState = browserState;
  result.checks.browser_state_resolved = browserState !== null && ! /Checking this device/i.test(browserState);
  result.screenshots.push(await screenshot(page, RUN_DIR, '05-browser-state.png'));

  result.checks.no_raw_event_slugs = !RAW_SLUG.test(body);
  result.checks.no_overflow_desktop = (await overflow(page)) <= 2;

  // Working Hours copy
  await page.goto(`${ROOT}/staff-working-schedules`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await settle(page);
  body = await text(page);
  result.texts.workingHours = body.slice(0, 800);
  result.checks.working_hours_copy = /supported location alerts/.test(body);
  result.screenshots.push(await screenshot(page, RUN_DIR, '06-working-hours.png'));

  // Tablet + mobile
  for (const [label, width, height, index] of [['tablet', 834, 1112, '07'], ['mobile', 390, 844, '08']]) {
    await page.setViewportSize({ width, height });
    await page.goto(`${ROOT}/alert-notification-preferences`, { waitUntil: 'domcontentloaded', timeout: 60000 });
    await settle(page);
    result.checks[`${label}_no_overflow`] = (await overflow(page)) <= 2;
    result.screenshots.push(await screenshot(page, RUN_DIR, `${index}-${label}.png`));
  }

  result.checks.no_console_errors = result.consoleErrors.length === 0;
  result.failedChecks = Object.entries(result.checks).filter(([, passed]) => !passed).map(([name]) => name);
  result.passed = result.failedChecks.length === 0;
} finally {
  await context.close();
  await browser.close();
}

console.log(JSON.stringify(result));
