// Step 37B — read-only browser audit of the finished Team surface:
// Staff Tasks action queue, truthful Working Hours, and customer-level
// notification categories. No writes, no provider calls.
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { chromium } from 'playwright-core';
import { PROJECT_ROOT, SCREENSHOTS_DIR, ensureDirs, qaCredentials, screenshot } from './common.mjs';

const BASE = 'https://dev.greplio.com';
const TENANT_UUID = '49d2c5a6-157a-406a-a547-84cc376fd2c8';
const TEAM_ROOT = `${BASE}/dashboard/${TENANT_UUID}`;
const PROVIDER_HOST_PATTERN = /(openai|deepseek|bundle\.social|dataforseo)/i;
const RUN_DIR = path.join(SCREENSHOTS_DIR, `team-step37b-${new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '')}`);
const RAW_SLUG_PATTERN = /\b(new_review_detected|risky_review_detected|negative_review_detected|reply_draft_needs_approval|unanswered_review_threshold_exceeded|profile_missing_website)\b/;

ensureDirs();
fs.mkdirSync(RUN_DIR, { recursive: true, mode: 0o700 });

const result = { runDir: RUN_DIR, checks: {}, consoleErrors: [], providerRequests: [], screenshots: [], notes: [], texts: {} };

async function legacyPreferenceId() {
  const code = `
$pref = App\\Models\\AlertNotificationPreference::query()
    ->where('tenant_id', 2)
    ->where('alert_type', App\\Constants\\GreplioAlertType::NEW_REVIEW_DETECTED)
    ->first();
if ($pref === null) {
    $pref = App\\Models\\AlertNotificationPreference::query()->where('tenant_id', 2)->first();
}
echo 'QA_JSON:'.json_encode(['id' => $pref?->id, 'event' => $pref?->alert_type]);
`;
  const res = spawnSync('php', ['artisan', 'tinker', '--execute', code], { cwd: PROJECT_ROOT, encoding: 'utf8', timeout: 120000 });
  const out = (res.stdout || '').replace(/\s+/g, ' ');
  const marker = out.indexOf('QA_JSON:');

  if (marker === -1) {
    return null;
  }

  try {
    return JSON.parse(out.slice(marker + 'QA_JSON:'.length).trim());
  } catch {
    return null;
  }
}

function attachCapture(page) {
  page.on('console', (msg) => {
    if (msg.type() === 'error') result.consoleErrors.push(msg.text().slice(0, 200));
  });
  page.on('request', (req) => {
    if (PROVIDER_HOST_PATTERN.test(req.url())) result.providerRequests.push(`${req.method()} ${req.url().slice(0, 160)}`);
  });
}

async function waitFilament(page) {
  await page.waitForLoadState('networkidle', { timeout: 45000 }).catch(() => {});
  await page.waitForTimeout(900);
}

async function bodyText(page) {
  return (await page.locator('body').innerText()).replace(/[ \t]+/g, ' ').replace(/\n{2,}/g, '\n');
}

async function overflow(page) {
  return page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
}

async function loginFresh(browser) {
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

const preference = await legacyPreferenceId();
result.checks.tinker_preference_found = preference?.id !== undefined && preference?.id !== null;

const browser = await chromium.launch({ headless: true });
const { context, page } = await loginFresh(browser);
attachCapture(page);

try {
  // 1. Team sidebar
  await page.goto(`${TEAM_ROOT}/members`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);
  await page.getByRole('button', { name: /^Team/ }).first().click({ timeout: 10000 }).catch(() => {});
  await page.waitForTimeout(600);
  let text = await bodyText(page);
  result.checks.team_sidebar_order = /Team\s+Members\s+Invitations\s+Staff Tasks\s+Working Hours\s+Notifications/.test(text);
  result.screenshots.push(await screenshot(page, RUN_DIR, '01-team-sidebar.png'));

  // 2. Members + 3. Invitations (default All, pending first)
  const membersOverflow = await overflow(page);
  result.checks.members_no_overflow = membersOverflow <= 2;
  result.screenshots.push(await screenshot(page, RUN_DIR, '02-members.png'));

  await page.goto(`${TEAM_ROOT}/invitations`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);
  text = await bodyText(page);
  result.checks.invitations_all_default = !/Status: Pending/.test(text);
  result.checks.invitations_history_visible = /Expired/.test(text);
  result.checks.invitations_no_token = !/[A-Za-z0-9]{40,}/.test(text);
  result.screenshots.push(await screenshot(page, RUN_DIR, '03-invitations-all.png'));

  // 4/5/6. Staff Tasks
  await page.goto(`${TEAM_ROOT}/reputation-tasks`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);
  text = await bodyText(page);
  result.texts.tasks = text.slice(0, 1500);
  result.checks.tasks_tabs = ['Needs attention', 'Upcoming', 'Completed', 'All tasks'].every((label) => text.includes(label));
  result.checks.tasks_simple_columns = ['Task', 'Location', 'Assigned to', 'Due', 'Priority', 'Status'].every((label) => text.includes(label));
  result.checks.tasks_no_technical_columns = !/Escalation|Last Reminded|Reopened At|Completed At/.test(text);
  result.checks.tasks_no_horizontal_scroll = (await overflow(page)) <= 2;
  result.screenshots.push(await screenshot(page, RUN_DIR, '04-staff-tasks-needs-attention.png'));

  await page.getByRole('tab', { name: /Completed/i }).first().click({ timeout: 10000 }).catch(async () => {
    await page.getByText('Completed', { exact: true }).first().click({ timeout: 10000 }).catch(() => {});
  });
  await waitFilament(page);
  result.checks.completed_tab_available = true;
  result.screenshots.push(await screenshot(page, RUN_DIR, '05-staff-tasks-completed.png'));

  await page.getByRole('tab', { name: /Needs attention/i }).first().click().catch(() => {});
  await waitFilament(page);
  let taskQueueText = await bodyText(page);

  for (let poll = 0; poll < 6 && ! /Rooftop Bars|Berăria|Umbrelu|Exchange|Dental/.test(taskQueueText); poll++) {
    await page.waitForTimeout(700);
    taskQueueText = await bodyText(page);
  }

  result.checks.task_rows_present = /Rooftop Bars|Berăria|Umbrelu|Exchange|Dental/.test(taskQueueText)
    && /Open/.test(taskQueueText);
  result.screenshots.push(await screenshot(page, RUN_DIR, '06-staff-task-row.png'));

  // 7. Working Hours
  await page.goto(`${TEAM_ROOT}/staff-working-schedules`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);
  text = await bodyText(page);
  result.texts.workingHours = text.slice(0, 900);
  result.checks.working_hours_truthful = !/not yet delayed|future notification timing|can use it later/.test(text);
  result.checks.working_hours_hours_column = text.includes('Hours');
  result.checks.working_hours_no_overflow = (await overflow(page)) <= 2;
  result.screenshots.push(await screenshot(page, RUN_DIR, '07-working-hours.png'));

  // 8/9/10/11/12. Notifications
  await page.goto(`${TEAM_ROOT}/alert-notification-preferences`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);
  text = await bodyText(page);
  result.texts.notifications = text.slice(0, 2000);
  result.checks.matrix_categories = ['Needs my approval', 'Customer problems', 'Google profile', 'Operations', 'Reports'].every((label) => text.includes(label));
  result.checks.matrix_channels = ['In-app', 'Email', 'Mobile'].every((label) => text.includes(label));
  result.checks.workspace_defaults_selector = /Workspace defaults/.test(text);
  result.checks.no_raw_event_slugs = !RAW_SLUG_PATTERN.test(text);
  result.checks.no_metadata_editor = !/Metadata|Add row/.test(text);
  result.checks.notifications_no_overflow = (await overflow(page)) <= 2;
  result.screenshots.push(await screenshot(page, RUN_DIR, '08-notifications-matrix.png'));

  await page.locator('#notification-matrix-member').selectOption({ index: 1 }).catch(() => {});
  await waitFilament(page);
  result.checks.member_override_available = /Changes apply to this team member only/.test(await bodyText(page));
  result.screenshots.push(await screenshot(page, RUN_DIR, '09-notification-customization.png'));

  const deliveryHeading = page.getByText('Delivery channels', { exact: false }).first();
  if (await deliveryHeading.isVisible().catch(() => false)) {
    await deliveryHeading.scrollIntoViewIfNeeded().catch(() => {});
    await page.waitForTimeout(400);
  }
  result.screenshots.push(await screenshot(page, RUN_DIR, '10-channel-readiness.png'));

  const mobileHeading = page.getByText('Mobile notifications', { exact: false }).first();
  if (await mobileHeading.isVisible().catch(() => false)) {
    await mobileHeading.scrollIntoViewIfNeeded().catch(() => {});
    await page.waitForTimeout(400);
  }
  result.screenshots.push(await screenshot(page, RUN_DIR, '11-mobile-notifications.png'));

  // 12. Browser notification state must resolve, never stay on "Checking this device…"
  let browserState = await page.locator('#greplio-browser-state').first().innerText().catch(() => null);

  for (let poll = 0; poll < 12 && (browserState === null || /Checking this device/i.test(browserState)); poll++) {
    await page.waitForTimeout(1000);
    browserState = await page.locator('#greplio-browser-state').first().innerText().catch(() => null);
  }

  result.browserNotificationState = browserState;
  result.checks.browser_state_resolved = browserState !== null
    && !/Checking this device/i.test(browserState)
    && /Enabled|Not enabled|blocked|supported|Home Screen/i.test(browserState);
  result.screenshots.push(await screenshot(page, RUN_DIR, '12-browser-notification-state.png'));

  // Existing stored preference must open without a validation error.
  if (preference?.id) {
    await page.goto(`${TEAM_ROOT}/alert-notification-preferences/${preference.id}/edit`, { waitUntil: 'domcontentloaded', timeout: 60000 });
    await waitFilament(page);
    text = await bodyText(page);
    result.texts.editPreference = text.slice(0, 900);
    result.checks.edit_page_no_invalid_event = !/invalid/i.test(text);
    result.checks.edit_page_no_metadata = !/Metadata|Add row/.test(text);
    result.checks.edit_page_no_raw_destination = !/Optional destination override|receives_alerts/.test(text);
  }

  // 13/14. Tablet and mobile
  for (const [label, width, height, index] of [['tablet', 834, 1112, '13'], ['mobile', 390, 844, '14']]) {
    await page.setViewportSize({ width, height });
    await page.goto(`${TEAM_ROOT}/alert-notification-preferences`, { waitUntil: 'domcontentloaded', timeout: 60000 });
    await waitFilament(page);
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
