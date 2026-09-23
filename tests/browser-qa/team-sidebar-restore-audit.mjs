// Read-only browser verification of the restored Team sidebar and the
// dedicated Invitations page. No writes, no provider calls.
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright-core';
import { SCREENSHOTS_DIR, ensureDirs, qaCredentials, screenshot } from './common.mjs';

const BASE = 'https://dev.greplio.com';
const TENANT_UUID = '49d2c5a6-157a-406a-a547-84cc376fd2c8';
const TEAM_ROOT = `${BASE}/dashboard/${TENANT_UUID}`;
const PROVIDER_HOST_PATTERN = /(openai|deepseek|bundle\.social|dataforseo)/i;
const RUN_DIR = path.join(SCREENSHOTS_DIR, `team-sidebar-${new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '')}`);

ensureDirs();
fs.mkdirSync(RUN_DIR, { recursive: true, mode: 0o700 });

const result = { runDir: RUN_DIR, checks: {}, consoleErrors: [], providerRequests: [], screenshots: [], notes: [] };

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
  await page.waitForTimeout(800);
}

async function bodyText(page) {
  return (await page.locator('body').innerText()).replace(/\s+/g, ' ');
}

/** The Team group order as the customer sees it in the sidebar. */
const TEAM_ORDER_PATTERN = /Team\s+Members\s+Invitations\s+Staff Tasks\s+Working Hours\s+Notifications/;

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

const browser = await chromium.launch({ headless: true });
const { context, page } = await loginFresh(browser);
attachCapture(page);

try {
  // Sidebar — the Team group order is the customer contract.
  const members = await page.goto(`${TEAM_ROOT}/members`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);
  let text = await bodyText(page);

  result.checks.members_ok = members.status() === 200;
  result.checks.members_title = /Members/.test(text);
  result.checks.members_subtitle = /People who can access this workspace and what they are responsible for/.test(text);
  result.checks.members_invite_action = /Invite member/.test(text);
  result.checks.members_invitations_line = /(invitations? pending|expired invitations?|No invitations pending)/.test(text);
  result.checks.members_view_invitations = /View invitations/.test(text);
  result.checks.members_no_invitation_management = !/Resend invitation|Revoke invitation/.test(text);
  result.screenshots.push(await screenshot(page, RUN_DIR, '01-members-desktop.png'));

  /* The Team group starts collapsed, so expand it the way a customer would. */
  await page.getByRole('button', { name: /^Team/ }).first().click({ timeout: 10000 }).catch(() => {});
  await page.waitForTimeout(600);
  result.checks.team_group_order = TEAM_ORDER_PATTERN.test(await bodyText(page));

  // Invitations — its own Team page.
  const invitations = await page.goto(`${TEAM_ROOT}/invitations`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);
  text = await bodyText(page);

  result.checks.invitations_ok = invitations.status() === 200;
  result.checks.invitations_columns = ['Person / Email', 'Workspace role', 'Location access', 'Sent', 'Status'].every((label) => text.includes(label));
  /* The status filter is applied by default, so the live work is what loads first. */
  result.checks.invitations_default_filter = /Active filters/.test(text) && /Status: Pending/.test(text);
  result.checks.invitations_no_token = !/[a-zA-Z0-9]{40,}/.test(text);
  result.checks.invitations_no_internal_labels = !/predicate|issue_key|expires_at|token/i.test(text);
  result.screenshots.push(await screenshot(page, RUN_DIR, '02-invitations-desktop.png'));
  result.invitationsText = text.slice(0, 1200);

  /*
   * History state — expired invitations are hidden from the default view but the
   * page must say how many are waiting and where to find them.
   */
  result.checks.empty_state_points_at_history = /No pending invitations/.test(text)
    && /expired invitations? still need a new invite/.test(text)
    && /Status filter/.test(text);
  result.screenshots.push(await screenshot(page, RUN_DIR, '03-invitations-empty.png'));

  // Working hours + notifications deep links.
  const workingHours = await page.goto(`${TEAM_ROOT}/staff-working-schedules`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);
  result.checks.working_hours_ok = workingHours.status() === 200;
  result.checks.working_hours_title = /Working Hours/.test(await bodyText(page));
  result.screenshots.push(await screenshot(page, RUN_DIR, '04-working-hours-desktop.png'));

  const notifications = await page.goto(`${TEAM_ROOT}/alert-notification-preferences`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);
  result.checks.notifications_ok = notifications.status() === 200;
  result.screenshots.push(await screenshot(page, RUN_DIR, '05-notifications-desktop.png'));

  // Active states — each Team destination must mark its own sidebar item.
  const activeStates = {};

  for (const [label, slug] of [
    ['Members', 'members'],
    ['Invitations', 'invitations'],
    ['Staff Tasks', 'reputation-tasks'],
    ['Working Hours', 'staff-working-schedules'],
    ['Notifications', 'alert-notification-preferences'],
  ]) {
    await page.goto(`${TEAM_ROOT}/${slug}`, { waitUntil: 'domcontentloaded', timeout: 60000 });
    await waitFilament(page);
    const active = await page.evaluate(() => {
      /* Filament marks the current destination on its sidebar list item. */
      const current = document.querySelector('nav li.fi-active > a, nav li.fi-active [aria-current="page"]');
      return (current?.innerText || '').replace(/\s+/g, ' ').trim().slice(0, 40);
    });
    activeStates[label] = active;
    result.checks[`active_state_${slug}`] = active === label;
  }

  result.activeStates = activeStates;

  // Tablet and mobile — the roster and the invitation page must not overflow.
  for (const [label, width, height] of [['tablet', 834, 1112], ['mobile', 390, 844]]) {
    await page.setViewportSize({ width, height });

    for (const [name, url] of [['members', `${TEAM_ROOT}/members`], ['invitations', `${TEAM_ROOT}/invitations`]]) {
      await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 60000 });
      await waitFilament(page);
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
      result.checks[`${label}_${name}_no_overflow`] = overflow <= 2;

      if (name === 'members') {
        result.screenshots.push(await screenshot(page, RUN_DIR, `0${label === 'tablet' ? 6 : 7}-${label}.png`));
      }
    }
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
