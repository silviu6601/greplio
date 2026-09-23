// Step 37C — read-only browser audit of the final Team surface:
// workload rollup, working-hours truth, notification cleanup and invitation
// lifecycle actions. No writes, no provider calls.
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright-core';
import { SCREENSHOTS_DIR, ensureDirs, qaCredentials, screenshot } from './common.mjs';

const BASE = 'https://dev.greplio.com';
const TENANT_UUID = '49d2c5a6-157a-406a-a547-84cc376fd2c8';
const ROOT = `${BASE}/dashboard/${TENANT_UUID}`;
const PROVIDER_HOST_PATTERN = /(openai|deepseek|bundle\.social|dataforseo)/i;
const RAW_SLUG_PATTERN = /\b(new_review_detected|risky_review_detected|negative_review_detected|reply_draft_needs_approval|unanswered_review_threshold_exceeded|review_reply_draft|reply_to_reviews)\b/;
const RUN_DIR = path.join(SCREENSHOTS_DIR, `team-step37c-${new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '')}`);

ensureDirs();
fs.mkdirSync(RUN_DIR, { recursive: true, mode: 0o700 });

const result = { runDir: RUN_DIR, checks: {}, consoleErrors: [], providerRequests: [], screenshots: [], texts: {} };

function attachCapture(page) {
  page.on('console', (msg) => {
    if (msg.type() === 'error') result.consoleErrors.push(msg.text().slice(0, 200));
  });
  page.on('request', (req) => {
    if (PROVIDER_HOST_PATTERN.test(req.url())) result.providerRequests.push(`${req.method()} ${req.url().slice(0, 160)}`);
  });
}

async function settle(page) {
  await page.waitForLoadState('networkidle', { timeout: 45000 }).catch(() => {});
  await page.waitForTimeout(900);
}

async function text(page) {
  return (await page.locator('body').innerText()).replace(/[ \t]+/g, ' ').replace(/\n{2,}/g, '\n');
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
attachCapture(page);

try {
  // 1. Staff Tasks workload first viewport
  await page.goto(`${ROOT}/staff-tasks`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await settle(page);
  let body = await text(page);
  result.texts.workload = body.slice(0, 1800);
  const rowCount = await page.locator('table tbody tr').count();
  result.workloadRowCount = rowCount;
  result.checks.workload_rows_are_rolled_up = rowCount > 0 && rowCount <= 20;
  result.checks.workload_columns = ['Work', 'Items', 'Assigned to', 'Due', 'Priority', 'Status'].every((label) => body.includes(label));
  result.checks.workload_hides_technical = !/Escalation|Last Reminded|Reopened At|reply_to_reviews/.test(body);
  result.checks.workload_no_inline_action_overload = !/Mark Complete Send reminder now Skip Task Edit Delete/.test(body);
  result.checks.workload_no_horizontal_scroll = (await overflow(page)) <= 2;
  result.screenshots.push(await screenshot(page, RUN_DIR, '01-staff-tasks-workload.png'));

  // 2/3/4. Each manager workload row is present with its CTA
  result.checks.workload_managers = ['Review replies', 'Customer issues', 'Google Profile'].every((label) => body.includes(label));
  result.checks.review_replies_row = /Review replies/.test(body);
  result.checks.customer_issues_row = /Customer issues/.test(body);
  result.checks.profile_row = /Google Profile/.test(body);
  result.screenshots.push(await screenshot(page, RUN_DIR, '02-reviews-workload.png'));
  result.screenshots.push(await screenshot(page, RUN_DIR, '03-customer-issues-workload.png'));
  result.screenshots.push(await screenshot(page, RUN_DIR, '04-profile-workload.png'));

  // 5. workload drawer
  await page.locator('table tbody tr').first().getByRole('button', { name: /More/i }).first().click({ timeout: 10000 }).catch(() => {});
  await page.waitForTimeout(500);
  await page.getByRole('menuitem', { name: /View assignments/i }).first().click({ timeout: 10000 }).catch(async () => {
    await page.getByText('View assignments', { exact: false }).first().click({ timeout: 10000 }).catch(() => {});
  });
  await page.waitForTimeout(1200);
  body = await text(page);
  result.checks.workload_drawer_open = /View assignments|Each assignment is an accountability record/i.test(body);
  result.screenshots.push(await screenshot(page, RUN_DIR, '05-workload-drawer.png'));
  await page.keyboard.press('Escape').catch(() => {});
  await page.waitForTimeout(400);

  // 6. history
  await page.goto(`${ROOT}/reputation-tasks`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await settle(page);
  body = await text(page);
  result.checks.history_reachable = /Staff Tasks/.test(body) && /Completed|All tasks/.test(body);
  result.screenshots.push(await screenshot(page, RUN_DIR, '06-history.png'));

  // 7/8. Working hours
  await page.goto(`${ROOT}/staff-working-schedules`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await settle(page);
  body = await text(page);
  result.texts.workingHours = body.slice(0, 1400);
  result.checks.working_hours_states = /(Incomplete schedule|Active)/.test(body) && /Hours/.test(body);
  result.checks.working_hours_incomplete_labelled = ! /not yet delayed|future notification timing/i.test(body);
  result.screenshots.push(await screenshot(page, RUN_DIR, '07-working-hours.png'));

  await page.locator('table tbody tr').first().getByRole('button', { name: /(Fix schedule|Edit)/i }).first().click({ timeout: 10000 }).catch(() => {});
  await page.waitForTimeout(1500);
  body = await text(page);
  result.checks.working_hours_form_open = /Timezone|Start|End/.test(body);
  result.checks.working_hours_form_has_time_inputs = (await page.locator('input[type="time"], input[type="text"]').count()) > 0;
  result.screenshots.push(await screenshot(page, RUN_DIR, '08-working-hours-form.png'));
  await page.keyboard.press('Escape').catch(() => {});
  await page.waitForTimeout(400);

  // 9/10/11/12. Notifications
  await page.goto(`${ROOT}/alert-notification-preferences`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await settle(page);
  body = await text(page);
  result.texts.notifications = body.slice(0, 2200);
  result.checks.notification_categories = ['Needs my approval', 'Customer problems', 'Google profile', 'Operations', 'Reports'].every((label) => body.includes(label));
  result.checks.notification_channels = ['In-app', 'Email', 'Mobile'].every((label) => body.includes(label));
  result.checks.notification_no_raw_slug = !RAW_SLUG_PATTERN.test(body);
  result.checks.notification_no_metadata = !/Metadata|Add row/.test(body);
  result.checks.notification_no_granular_table = !/Add custom rule|Reset to defaults/.test(body);
  result.checks.notification_no_overflow = (await overflow(page)) <= 2;
  result.screenshots.push(await screenshot(page, RUN_DIR, '09-notifications-top.png'));

  // 10. mobile five-category controls
  const mobileLabels = await page.locator('#greplio-mobile-category-list label').allInnerTexts().catch(() => []);
  result.mobileCategories = mobileLabels.map((label) => label.trim());
  result.checks.mobile_categories_unique = mobileLabels.length >= 5
    && new Set(mobileLabels.map((label) => label.trim())).size === mobileLabels.length;
  result.checks.mobile_categories_include_profile = mobileLabels.some((label) => /Google profile/i.test(label));
  result.screenshots.push(await screenshot(page, RUN_DIR, '10-mobile-categories.png'));

  // 11. browser notification state
  let browserState = await page.locator('#greplio-browser-state').first().innerText().catch(() => null);
  for (let poll = 0; poll < 12 && (browserState === null || /Checking this device/i.test(browserState)); poll++) {
    await page.waitForTimeout(1000);
    browserState = await page.locator('#greplio-browser-state').first().innerText().catch(() => null);
  }
  result.browserNotificationState = browserState;
  result.checks.browser_state_resolved = browserState !== null
    && !/Checking this device/i.test(browserState)
    && /Enabled|Not enabled|blocked|supported|Home Screen/i.test(browserState);
  result.screenshots.push(await screenshot(page, RUN_DIR, '11-browser-notification-state.png'));

  // 12. advanced rules stay secondary
  const advanced = await page.goto(`${ROOT}/alert-notification-preferences/advanced-rules`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await settle(page);
  body = await text(page);
  result.checks.advanced_rules_page = advanced.status() === 200 && /Advanced notification rules/.test(body);
  result.checks.advanced_rules_no_slugs = !RAW_SLUG_PATTERN.test(body);
  result.screenshots.push(await screenshot(page, RUN_DIR, '12-advanced-rules.png'));

  // 13. invitation lifecycle actions
  await page.goto(`${ROOT}/invitations`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await settle(page);
  body = await text(page);
  result.texts.invitations = body.slice(0, 1600);
  result.checks.invitations_no_expired_revoke = ! /Invite again[^\n]*Revoke/.test(body);
  result.checks.invitations_actions = /Invite again|View member|Resend invitation|Copy invitation link/.test(body);
  result.screenshots.push(await screenshot(page, RUN_DIR, '13-invitations-lifecycle.png'));

  // 14/15. tablet + mobile for the workload page
  for (const [label, width, height, index] of [['tablet', 834, 1112, '14'], ['mobile', 390, 844, '15']]) {
    await page.setViewportSize({ width, height });
    await page.goto(`${ROOT}/staff-tasks`, { waitUntil: 'domcontentloaded', timeout: 60000 });
    await settle(page);
    result.checks[`${label}_no_overflow`] = (await overflow(page)) <= 2;
    result.screenshots.push(await screenshot(page, RUN_DIR, `${index}-${label}.png`));
  }

  result.checks.no_console_errors = result.consoleErrors.length === 0;
  result.checks.no_provider_requests = result.providerRequests.length === 0;
  result.failedChecks = Object.entries(result.checks).filter(([, passed]) => !passed).map(([name]) => name);
  result.passed = result.failedChecks.length === 0;
} finally {
  await context.close();
  await browser.close();
}

console.log(JSON.stringify(result));
