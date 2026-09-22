// Step 35B — read-only browser verification of the KISS Profile Manager.
//
// Checks the location-manager page (one row per location, one primary task),
// the three customer states, the drawer (primary task, grouped secondary work,
// verification), the rollback-safe layouts and zero provider/AI calls.
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { chromium } from 'playwright-core';
import { PROJECT_ROOT, SCREENSHOTS_DIR, ensureDirs, qaCredentials, screenshot, screenshotFull } from './common.mjs';

const BASE = 'https://dev.greplio.com';
const TENANT_UUID = '49d2c5a6-157a-406a-a547-84cc376fd2c8';
const FOREIGN_TENANT_UUID = '9f9cb521-cedc-375c-8768-ba7799c1f8c9';
const URL_PATH = `${BASE}/dashboard/${TENANT_UUID}/google-profile-health`;
const RUN_STAMP = new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '');
const RUN_DIR = path.join(SCREENSHOTS_DIR, `profile-health-manager-${RUN_STAMP}`);
const PROVIDER_HOST_PATTERN = /(openai|deepseek|bundle\.social|dataforseo)/i;
const FORBIDDEN = ['predicate', 'condition_signature', 'GREPLIO_CAN_DO', 'deepseek', 'prompt_version', 'issue_key'];

ensureDirs();
fs.mkdirSync(RUN_DIR, { recursive: true, mode: 0o700 });

const result = {
  url: URL_PATH,
  capturedAt: new Date().toISOString(),
  runDir: RUN_DIR,
  checks: {},
  cards: [],
  drawers: {},
  providerRequests: [],
  consoleErrors: [],
  screenshots: [],
  notes: [],
};

function tinkerJson(code) {
  const res = spawnSync('php', ['artisan', 'tinker', '--execute', code], {
    cwd: PROJECT_ROOT,
    encoding: 'utf8',
    timeout: 120000,
  });
  const output = (res.stdout || '').replace(/\s+/g, ' ');
  const marker = output.indexOf('QA_JSON:');

  if (marker === -1) {
    result.notes.push(`tinker failed: ${(res.stderr || '').slice(0, 200)}`);

    return null;
  }

  try {
    return JSON.parse(output.slice(marker + 'QA_JSON:'.length).trim());
  } catch (error) {
    result.notes.push(`tinker unparsable: ${String(error).slice(0, 160)}`);

    return null;
  }
}

function expectations() {
  return tinkerJson(`
$user = App\\Models\\User::query()->where('email', 'tomtoe6600@gmail.com')->first();
auth()->login($user);
Filament\\Facades\\Filament::setCurrentPanel(Filament\\Facades\\Filament::getPanel('dashboard'));
$tenant = App\\Models\\Tenant::find(2);
Filament\\Facades\\Filament::setTenant($tenant);
$contract = app(App\\Services\\Greplio\\ProfileManager\\ProfileHealthCustomerContract::class);
$board = $contract->board($tenant);
echo 'QA_JSON:'.json_encode([
  'summary' => $board['summary'],
  'locations' => array_map(fn ($row) => [
    'location_id' => $row['location_id'],
    'location' => $row['location'],
    'state' => $row['state'],
    'status_label' => $row['status_label'],
    'most_important' => $row['most_important'],
    'action_label' => $row['action_label'],
    'secondary_count' => $row['secondary_count'],
  ], $board['locations']),
], JSON_UNESCAPED_UNICODE);
`);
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
  await page.waitForTimeout(2000);

  const cookies = await context.cookies();
  await context.close();

  return cookies;
}

async function waitFilament(page) {
  await page.waitForLoadState('networkidle', { timeout: 45000 }).catch(() => {});
  await page.waitForTimeout(800);
}

function attachCapture(page) {
  const consoleErrors = [];
  const providerRequests = [];
  const missingResources = [];

  page.on('console', (msg) => {
    if (msg.type() === 'error') consoleErrors.push(msg.text().slice(0, 200));
  });
  page.on('response', (response) => {
    if (response.status() === 404) missingResources.push(response.url().slice(0, 160));
  });
  page.on('request', (req) => {
    if (PROVIDER_HOST_PATTERN.test(req.url())) providerRequests.push(`${req.method()} ${req.url().slice(0, 160)}`);
  });

  return { consoleErrors, providerRequests, missingResources };
}

async function openDrawer(page, locationName) {
  await page.goto(URL_PATH, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);

  const row = page.locator('table tbody tr').filter({ hasText: locationName }).first();

  if (! (await row.isVisible().catch(() => false))) {
    return null;
  }

  await row.getByRole('button', { name: 'Details' }).first().click({ timeout: 15000 }).catch(() => {});

  for (let poll = 0; poll < 12; poll++) {
    await page.waitForTimeout(500);
    const text = (await page.locator('body').innerText()).replace(/\s+/g, ' ');

    if (/profile summary/i.test(text)) {
      return text;
    }
  }

  return (await page.locator('body').innerText()).replace(/\s+/g, ' ');
}

const checks = result.checks;
const failedChecks = [];

function record(name, passed, detail = null) {
  checks[name] = passed;

  if (!passed) failedChecks.push(detail ? `${name}: ${detail}` : name);
}

async function main() {
  result.expectations = expectations();
  const exp = result.expectations || { summary: {}, locations: [] };

  const browser = await chromium.launch({ headless: true });
  const cookies = await loginFresh(browser);
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  await context.addCookies(cookies);
  const page = await context.newPage();
  const capture = attachCapture(page);

  await page.goto(URL_PATH, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);

  const body = (await page.locator('body').innerText()).replace(/\s+/g, ' ');
  result.screenshots.push(await screenshot(page, RUN_DIR, '01-manager-desktop.png'));

  record('page_title', body.includes('Google Profile Health'));
  record('subtitle', body.includes('Greplio keeps your Google Business Profile accurate, complete and active'));
  record('summary_line', /locations checked/.test(body) && /need attention/.test(body));
  record('no_internal_labels', !FORBIDDEN.some((term) => body.toLowerCase().includes(term.toLowerCase())), body.slice(0, 200));

  const rows = await page.locator('table tbody tr').evaluateAll((nodes) => nodes.map((node) => (node.innerText || '').replace(/\s+/g, ' ').trim()));
  result.cards = rows;
  record('one_row_per_location', rows.length === (exp.summary.locations ?? 0), `${rows.length} vs ${exp.summary.locations ?? 0}`);

  for (const location of exp.locations || []) {
    const row = rows.find((text) => text.includes(location.location));
    record(`row_${location.location_id}`, Boolean(row), location.location);

    if (row) {
      /*
       * The state badge lives in a responsive column: assert the badge element
       * is actually visible, not just present in the markup.
       */
      const badgeVisible = await page
        .locator('.fi-badge', { hasText: location.status_label })
        .first()
        .isVisible()
        .catch(() => false);
      checks[`row_state_${location.location_id}`] = row.includes(location.most_important) && badgeVisible;

      if (!checks[`row_state_${location.location_id}`]) failedChecks.push(`row_state_${location.location_id}: ${row.slice(0, 160)}`);
    }
  }

  const googlePostRow = rows.some((text) => /Create Google Post|Publish a current update/i.test(text));
  record('no_google_post_task', !googlePostRow);

  const actionLabels = (body.match(/Fix in Google|Review suggestion|Review and update/g) || []);
  record('primary_actions_present', actionLabels.length >= 1, actionLabels.join(','));

  /* Drawers for the five real locations. */
  const drawerTargets = ['Rooftop Bars NYC', 'Ber', 'La Umbrelu', 'RoofTop at Exchange', 'Dental Clinic'];
  const shots = ['02-rooftop-bars-drawer.png', '03-beraria-drawer.png', '04-la-umbrelute-drawer.png', '05-exchange-drawer.png', '06-dental-drawer.png'];

  for (let index = 0; index < drawerTargets.length; index++) {
    const text = await openDrawer(page, drawerTargets[index]);
    result.drawers[drawerTargets[index]] = (text || '').slice(0, 1500);
    const lower = (text || '').toLowerCase();
    const ok = Boolean(text) && lower.includes('profile summary') && lower.includes('most important') && lower.includes('verification');
    record(`drawer_${index + 1}`, ok, (text || '').slice(0, 160));

    if (text) result.screenshots.push(await screenshot(page, RUN_DIR, shots[index]));
    await page.keyboard.press('Escape').catch(() => {});
    await page.waitForTimeout(600);
  }

  /* Tablet + mobile. */
  const tablet = await browser.newContext({ viewport: { width: 834, height: 1112 } });
  await tablet.addCookies(cookies);
  const tabletPage = await tablet.newPage();
  await tabletPage.goto(URL_PATH, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(tabletPage);
  record('tablet_no_overflow', await tabletPage.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 2));
  result.screenshots.push(await screenshot(tabletPage, RUN_DIR, '07-tablet.png'));

  const mobile = await browser.newContext({ viewport: { width: 390, height: 844 } });
  await mobile.addCookies(cookies);
  const mobilePage = await mobile.newPage();
  await mobilePage.goto(URL_PATH, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(mobilePage);
  record('mobile_no_overflow', await mobilePage.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 2));
  const mobileText = await mobilePage.locator('body').innerText();
  record('mobile_state_and_action', /Needs you|Ready for you|Monitoring/.test(mobileText));
  result.screenshots.push(await screenshotFull(mobilePage, RUN_DIR, '08-mobile.png'));

  /* Tenant isolation. */
  result.consoleErrors = [...capture.consoleErrors];
  result.missingResources = [...capture.missingResources];

  /*
   * The foreign-tenant probe is expected to 403/404, so console/resource
   * assertions are frozen before it runs.
   */
  const foreign = await page.goto(`${BASE}/dashboard/${FOREIGN_TENANT_UUID}/google-profile-health`, { waitUntil: 'domcontentloaded' }).catch(() => null);
  result.foreignTenantStatus = foreign ? foreign.status() : null;
  record('foreign_tenant_denied', [403, 404].includes(result.foreignTenantStatus ?? 0), String(result.foreignTenantStatus));

  result.providerRequests = capture.providerRequests;
  record('no_provider_requests', capture.providerRequests.length === 0, capture.providerRequests.join(' | '));
  record('no_console_errors', result.consoleErrors.length === 0, result.consoleErrors.join(' | '));

  await browser.close();

  result.failedChecks = failedChecks;
  result.passed = failedChecks.length === 0;
  result.checksPassed = Object.values(checks).filter(Boolean).length;
  result.checksTotal = Object.keys(checks).length;

  fs.writeFileSync(path.join(RUN_DIR, 'profile-health-manager-summary.json'), JSON.stringify(result, null, 2), { mode: 0o600 });
  console.log(JSON.stringify(result));
  process.exit(result.passed ? 0 : 1);
}

main().catch((error) => {
  result.fatal = String(error && error.stack ? error.stack : error).slice(0, 800);
  result.failedChecks = ['unhandled_error'];
  console.log(JSON.stringify(result));
  process.exit(1);
});
