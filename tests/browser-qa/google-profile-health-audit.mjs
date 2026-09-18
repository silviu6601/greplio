// Step 28B — read-only browser verification of the Google Profile Health page.
//
// Verifies the one-row-per-location manager view, the right slide-over plans,
// truthful capability buttons, conditional ownership wording, the internal
// address-conflict warning, the workflow handoffs and that rendering makes zero
// AI/provider calls. It never writes to Google.
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { chromium } from 'playwright-core';
import { AUTH_STATE_PATH, PROJECT_ROOT, SCREENSHOTS_DIR, ensureDirs, screenshot, screenshotFull } from './common.mjs';

const BASE = 'https://dev.greplio.com';
const TENANT_UUID = '49d2c5a6-157a-406a-a547-84cc376fd2c8';
const FOREIGN_TENANT_UUID = '9f9cb521-cedc-375c-8768-ba7799c1f8c9';
const URL_PATH = `${BASE}/dashboard/${TENANT_UUID}/google-profile-health`;
const RUN_STAMP = new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '');
const RUN_DIR = path.join(SCREENSHOTS_DIR, `google-profile-health-${RUN_STAMP}`);
const PROVIDER_HOST_PATTERN = /(openai|deepseek|bundle\.social|dataforseo)/i;
const RANKING_CLAIM_PATTERN = /(will rank|ranks? (higher|first)|guarantee|boost your (ranking|visibility|seo)|move (you )?(up|higher) in search|keyword stuff)/i;

ensureDirs();
fs.mkdirSync(RUN_DIR, { recursive: true, mode: 0o700 });

function step(message) {
  console.error(`[google-profile-health-audit] ${message}`);
}

function tinkerJson(code) {
  const res = spawnSync('php', ['artisan', 'tinker', '--execute', code], {
    cwd: PROJECT_ROOT,
    encoding: 'utf8',
    timeout: 120000,
  });
  const output = (res.stdout || '').replace(/\s+/g, ' ');
  const marker = output.indexOf('QA_JSON:');

  if (marker === -1) {
    return null;
  }

  try {
    return JSON.parse(output.slice(marker + 'QA_JSON:'.length).trim());
  } catch {
    return null;
  }
}

async function waitTable(page) {
  await page.waitForSelector('table tbody tr', { timeout: 60000 }).catch(() => {});
  await page.waitForTimeout(1200);
}

async function rowTexts(page) {
  return page.locator('table tbody tr').allInnerTexts().catch(() => []);
}

async function drawerText(page) {
  const dialog = page.locator('[role="dialog"]').last();

  if (!(await dialog.count())) {
    return '';
  }

  return (await dialog.innerText().catch(() => '')) ?? '';
}

async function openDrawerFor(page, locationName) {
  const row = page.locator('table tbody tr', { hasText: locationName }).first();
  await row.waitFor({ state: 'visible', timeout: 30000 });
  await row.click({ timeout: 20000 }).catch(() => {});
  await page.waitForTimeout(2200);
}

async function closeDrawer(page) {
  await page.keyboard.press('Escape').catch(() => {});
  await page.waitForTimeout(900);
}

const result = {
  url: URL_PATH,
  capturedAt: new Date().toISOString(),
  runDir: RUN_DIR,
  checks: {},
  rows: [],
  headers: [],
  drawers: {},
  providerRequests: [],
  consoleErrors: [],
};

const expectations = tinkerJson(`
$service = app(App\\Services\\Greplio\\ProfileManager\\GoogleProfileManagerProductionService::class);
$tenant = App\\Models\\Tenant::find(2);
$plans = $service->plansForTenant(2)->values();
echo 'QA_JSON:'.json_encode([
  'location_count' => $plans->count(),
  'stale' => count($service->staleLocationIds($tenant)),
  'locations' => $plans->map(fn ($plan) => [
    'id' => $plan['location_id'],
    'name' => $plan['location_name'],
    'state' => $plan['state_label'],
    'fix_first' => $plan['fix_first']['title'] ?? null,
    'button' => $plan['fix_first']['button_label'] ?? null,
    'next' => count($plan['next_actions']),
    'warning' => $plan['data_warning'] !== null,
  ])->all(),
]);
`);

if (expectations === null) {
  console.log(JSON.stringify({ fatal: 'expectations_unavailable' }, null, 2));
  process.exit(1);
}

result.expectations = expectations;

const browser = await chromium.launch();
const context = await browser.newContext({ storageState: AUTH_STATE_PATH, viewport: { width: 1440, height: 1000 } });
const page = await context.newPage();
const providerRequests = [];

page.on('request', (request) => {
  if (PROVIDER_HOST_PATTERN.test(request.url())) {
    providerRequests.push(request.url().slice(0, 120));
  }
});
page.on('console', (message) => {
  if (message.type() === 'error') {
    result.consoleErrors.push(message.text().slice(0, 200));
  }
});

try {
  step('desktop table');
  await page.goto(URL_PATH, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitTable(page);

  result.headers = (await page.locator('table thead th').allInnerTexts().catch(() => [])).map((value) => value.trim());
  result.rows = await rowTexts(page);
  result.screenshots = [await screenshotFull(page, RUN_DIR, '01-desktop-table.png')];

  result.checks.one_row_per_location = result.rows.length === expectations.location_count;
  result.checks.default_columns = ['Location', 'Profile state', 'Fix first', 'Why', 'Action', 'Other improvements']
    .every((label) => result.headers.includes(label));
  result.checks.every_location_listed = expectations.locations
    .every((location) => result.rows.some((row) => row.includes(location.name)));
  result.checks.no_legacy_issue_rows = !result.rows.some((row) => /Missing business hours|Missing profile data can reduce customer confidence/i.test(row));
  result.checks.no_internal_metadata = !result.rows.some((row) =>
    /(deepseek|google-profile-manager:v2|GREPLIO_CAN_DO|OPEN_GOOGLE|issue_code|dataforseo|policy_pack)/i.test(row));
  result.checks.no_ranking_claims = !result.rows.some((row) => RANKING_CLAIM_PATTERN.test(row));
  result.checks.states_render = expectations.locations.every((location) => result.rows.some((row) => row.includes(location.state)));
  result.checks.all_plans_fresh = expectations.stale === 0;

  step('La Umbreluțe drawer (ownership wording)');
  await openDrawerFor(page, 'La Umbreluțe');
  const umbrella = await drawerText(page);
  result.drawers.la_umbrelute = umbrella.slice(0, 1400);
  result.screenshots.push(await screenshot(page, RUN_DIR, '02-la-umbrelute-drawer.png'));
  result.checks.drawer_sections = ['Profile summary', 'Fix first', 'Next improvements', 'What looks good', 'Other Greplio work']
    .every((label) => umbrella.includes(label));
  result.checks.claim_wording_conditional = umbrella.includes('Check owner access to this profile')
    && umbrella.includes('If you do not already manage this profile')
    && !/your profile is (unclaimed|not claimed)/i.test(umbrella);
  const drawerFooter = (await page.locator('.fi-modal-footer, [role="dialog"] footer').allInnerTexts().catch(() => []))
    .join(' ')
    .trim();
  result.drawerFooter = drawerFooter.slice(0, 200);
  result.checks.capability_button_truthful = /Open Google/.test(drawerFooter) && !/Report|Publish to Google/i.test(drawerFooter);
  result.checks.reviews_handoff = umbrella.includes('Open Reviews') && /reviews still need replies/i.test(umbrella);
  result.checks.posts_handoff = umbrella.includes('Open Google Posts');
  result.checks.next_actions_capped = expectations.locations.every((location) => location.next <= 3);
  result.checks.no_duplicated_review_task = !/Reply to customer reviews|Reply to pending/i.test(umbrella);
  await closeDrawer(page);

  step('RoofTop at Exchange Place drawer (data warning)');
  await openDrawerFor(page, 'RoofTop at Exchange Place');
  const rooftop = await drawerText(page);
  result.drawers.rooftop_exchange = rooftop.slice(0, 1400);
  result.screenshots.push(await screenshot(page, RUN_DIR, '03-rooftop-exchange-drawer.png'));
  result.checks.data_warning_present = rooftop.includes('We found conflicting address information in Greplio')
    && rooftop.includes('Confirm the correct address before changing either system');
  result.checks.no_google_fault_wording = !/fix your google address|update your google address/i.test(rooftop);
  await closeDrawer(page);

  step('Dental Clinic drawer');
  await openDrawerFor(page, 'Dental Clinic Demo Postify');
  const dental = await drawerText(page);
  result.drawers.dental = dental.slice(0, 1400);
  result.screenshots.push(await screenshot(page, RUN_DIR, '04-dental-clinic-drawer.png'));
  result.checks.dental_plain_description_action = dental.includes('Improve your business description')
    && !/address-only|poor_description|unhelpful/i.test(dental);
  await closeDrawer(page);

  step('tablet + mobile');
  await page.setViewportSize({ width: 834, height: 1112 });
  await page.waitForTimeout(1200);
  result.screenshots.push(await screenshotFull(page, RUN_DIR, '05-tablet.png'));
  result.checks.tablet_no_horizontal_overflow = await page
    .evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 2)
    .catch(() => false);

  await page.setViewportSize({ width: 390, height: 844 });
  await page.waitForTimeout(1200);
  result.screenshots.push(await screenshotFull(page, RUN_DIR, '06-mobile.png'));
  result.checks.mobile_no_horizontal_overflow = await page
    .evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 2)
    .catch(() => false);
  const mobileText = await page.locator('body').innerText();
  result.checks.mobile_keeps_fix_first = expectations.locations.some((location) => location.fix_first && mobileText.includes(location.fix_first));

  step('tenant isolation');
  const foreign = await page
    .goto(`${BASE}/dashboard/${FOREIGN_TENANT_UUID}/google-profile-health`, { waitUntil: 'domcontentloaded' })
    .catch(() => null);
  result.tenantIsolationStatus = foreign ? foreign.status() : null;
  result.checks.foreign_tenant_denied = [403, 404].includes(result.tenantIsolationStatus ?? 0);

  await context.close();
} catch (error) {
  result.fatal = String(error).slice(0, 400);
} finally {
  await browser.close();
}

result.providerRequests = providerRequests;
result.checks.no_provider_requests_on_render = providerRequests.length === 0;
result.passed = Object.values(result.checks).every(Boolean) && !result.fatal;

fs.writeFileSync(path.join(RUN_DIR, 'google-profile-health-summary.json'), JSON.stringify(result, null, 2), { mode: 0o600 });

console.log(JSON.stringify(result, null, 2));
process.exit(result.passed ? 0 : 1);
