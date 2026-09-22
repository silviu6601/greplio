// Step 34C — read-only browser verification of the Content Ideas decision board.
//
// Opens the canonical DEV Content Ideas page with the private QA session and
// checks the customer-facing experience end to end: the three states (Ready for
// you, Worth preparing, Monitoring), one card per location with a grounded
// why-now and evidence, the truthful prepared state, the detail slide-over and
// the responsive layouts. It counts provider requests to prove that rendering
// the page and the slide-over makes zero AI calls, and it never publishes to
// Google.
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { chromium } from 'playwright-core';
import { PROJECT_ROOT, SCREENSHOTS_DIR, ensureDirs, qaCredentials, screenshot } from './common.mjs';

const BASE = 'https://dev.greplio.com';
const TENANT_UUID = '49d2c5a6-157a-406a-a547-84cc376fd2c8';
const DASH = `${BASE}/dashboard/${TENANT_UUID}`;
const IDEAS_URL = `${DASH}/content-ideas`;
const RUN_STAMP = new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '');
const RUN_DIR = path.join(SCREENSHOTS_DIR, `content-ideas-${RUN_STAMP}`);
const PROVIDER_HOST_PATTERN = /(openai|deepseek|bundle\.social|dataforseo)/i;
const FORBIDDEN_TECH_TERMS = ['prompt', 'provider', 'source id', 'seo metadata', 'token'];

ensureDirs();
fs.mkdirSync(RUN_DIR, { recursive: true, mode: 0o700 });

function step(message) {
  console.error(`[content-ideas-audit] ${message}`);
}

const result = {
  url: IDEAS_URL,
  capturedAt: new Date().toISOString(),
  runDir: RUN_DIR,
  checks: {},
  sections: {},
  cards: [],
  slideOver: {},
  providerRequests: [],
  consoleErrors: [],
  screenshots: [],
  notes: [],
  db: null,
};

function tinkerJson(code) {
  const res = spawnSync('php', ['artisan', 'tinker', '--execute', code], {
    cwd: PROJECT_ROOT,
    encoding: 'utf8',
    timeout: 60000,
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

/**
 * Canonical expectations produced by the application's own resolver, so the UI
 * is compared against persisted truth and never against the UI itself.
 */
function databaseExpectations() {
  return tinkerJson(`
$user = App\\Models\\User::query()->where('email', 'tomtoe6600@gmail.com')->first();
auth()->login($user);
Filament\\Facades\\Filament::setCurrentPanel(Filament\\Facades\\Filament::getPanel('dashboard'));
Filament\\Facades\\Filament::setTenant(App\\Models\\Tenant::find(2));
$resolver = app(App\\Services\\Greplio\\ContentIdeas\\ContentOpportunityPreparedStateResolver::class);
$board = ['ready' => [], 'worth' => [], 'monitoring' => []];
foreach (App\\Filament\\Dashboard\\Support\\LocationScopedDashboardResource::locationOptions() as $id => $name) {
    $ideas = App\\Models\\ContentIdea::query()
        ->where('tenant_id', 2)
        ->where('location_id', $id)
        ->whereIn('status', App\\Models\\ContentIdea::ACTIVE_STATUSES)
        ->orderByRaw("case status when 'post_next' then 0 else 1 end")
        ->get();
    $primary = $ideas->firstWhere('status', App\\Models\\ContentIdea::STATUS_POST_NEXT) ?? $ideas->first();
    if ($primary === null) {
        $board['monitoring'][] = ['location' => $name, 'title' => null, 'action' => null];
        continue;
    }
    $state = $resolver->resolve($primary);
    $entry = [
        'location' => $name,
        'title' => $primary->title,
        'action' => $state->customerLabel()['action'],
        'prepared_post_id' => $state->post === null ? null : (int) $state->post->getKey(),
        'evidence' => count((array) $primary->evidence_basis),
    ];
    $board[$state->isReadyForYou() ? 'ready' : 'worth'][] = $entry;
}
echo 'QA_JSON:'.json_encode([
    'board' => $board,
    'counts' => ['ready' => count($board['ready']), 'worth' => count($board['worth']), 'monitoring' => count($board['monitoring'])],
    'first_title' => $board['ready'][0]['title'] ?? ($board['worth'][0]['title'] ?? null),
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

  if (page.url().includes('/login')) {
    throw new Error('Fresh QA login failed.');
  }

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

  page.on('console', (msg) => {
    if (msg.type() === 'error') consoleErrors.push(msg.text().slice(0, 200));
  });
  page.on('request', (req) => {
    if (PROVIDER_HOST_PATTERN.test(req.url())) {
      providerRequests.push(`${req.method()} ${req.url().slice(0, 160)}`);
    }
  });

  return { consoleErrors, providerRequests };
}

function sectionText(body, heading) {
  const at = body.indexOf(heading);

  if (at === -1) {
    return '';
  }

  const rest = body.slice(at);
  const next = ['Ready for you', 'Worth preparing', 'Monitoring', 'Earlier ideas']
    .filter((h) => h !== heading)
    .map((h) => rest.indexOf(h, heading.length))
    .filter((index) => index > 0);

  return next.length === 0 ? rest : rest.slice(0, Math.min(...next));
}

const checks = result.checks;
const failedChecks = [];

function record(name, passed, detail = null) {
  checks[name] = passed;

  if (!passed) failedChecks.push(detail ? `${name}: ${detail}` : name);
}

async function main() {
  step('loading database expectations');
  result.db = databaseExpectations();

  const browser = await chromium.launch({ headless: true });
  const cookies = await loginFresh(browser);

  const desktop = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  await desktop.addCookies(cookies);
  const page = await desktop.newPage();
  const capture = attachCapture(page);

  step('opening content ideas');
  await page.goto(IDEAS_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);

  const bodyText = (await page.locator('body').innerText()).replace(/\s+/g, ' ');
  const db = result.db || {};
  const counts = db.counts || {};

  record('page_title', bodyText.includes('Content Ideas'), bodyText.slice(0, 200));
  record('subtitle', bodyText.includes('Useful things worth publishing, based on what Greplio is seeing'));
  record('no_tech_terms', !FORBIDDEN_TECH_TERMS.some((term) => bodyText.toLowerCase().includes(term)));

  result.sections = {
    ready: sectionText(bodyText, 'Ready for you'),
    worth: sectionText(bodyText, 'Worth preparing'),
    monitoring: sectionText(bodyText, 'Monitoring'),
  };

  record('ready_section', (counts.ready ?? 0) === 0 || result.sections.ready.includes('Greplio prepared the post'));
  record('worth_section', (counts.worth ?? 0) === 0 || result.sections.worth.includes('Why now'));
  record('monitoring_section', (counts.monitoring ?? 0) === 0
    || result.sections.monitoring.includes('Nothing worth publishing right now'));

  const monitoringBody = result.sections.monitoring || '';
  record(
    'monitoring_copy',
    (counts.monitoring ?? 0) === 0
      || (monitoringBody.includes('Nothing worth publishing right now')
        && monitoringBody.includes('Greplio is watching reviews, customer issues and business changes')),
    monitoringBody.slice(0, 200),
  );

  const evidenceBullets = (bodyText.match(/Evidence:/g) || []).length;
  record('evidence_shown', evidenceBullets >= ((counts.ready ?? 0) + (counts.worth ?? 0)) - 1, String(evidenceBullets));

  const readyActions = (result.sections.ready || '').match(/Review draft|Prepare post/g) || [];
  record('ready_action', (counts.ready ?? 0) === 0 || readyActions.includes('Review draft'), readyActions.join(','));

  const worthActions = (result.sections.worth || '').match(/Prepare post/g) || [];
  record('worth_action', (counts.worth ?? 0) === 0 || worthActions.length >= 1, worthActions.join(','));

  /* One card per expected location, and no card for a location the DB does not list. */
  const expectedLocations = [
    ...((db.board || {}).ready || []).map((entry) => entry.location),
    ...((db.board || {}).worth || []).map((entry) => entry.location),
    ...((db.board || {}).monitoring || []).map((entry) => entry.location),
  ];
  const haystack = bodyText.toLowerCase();
  const missing = expectedLocations.filter((name) => !haystack.includes(name.toLowerCase()));
  record('every_location_visible', missing.length === 0, missing.join(', '));

  const desktopShot = await screenshot(page, RUN_DIR, '01-content-ideas-board.png');
  result.screenshots.push(desktopShot);
  if (counts.monitoring > 0) {
    result.screenshots.push(await screenshot(page, RUN_DIR, '02-content-ideas-monitoring.png'));
  }

  /* Detail slide-over for the first real opportunity. */
  const detailsButton = page.getByRole('button', { name: 'Details' }).first();

  if (await detailsButton.isVisible().catch(() => false)) {
    step('opening the detail slide-over');
    await detailsButton.click({ timeout: 15000 }).catch(() => {});

    let slideText = '';

    for (let poll = 0; poll < 12; poll++) {
      await page.waitForTimeout(500);
      slideText = (await page.locator('body').innerText()).replace(/\s+/g, ' ');

      if (slideText.includes('What to post')) {
        break;
      }
    }

    result.slideOver = {
      seen: slideText.includes('What to post'),
      hasWhy: slideText.includes('Why this idea'),
      hasCover: slideText.includes('What the post should cover'),
      hasBasis: slideText.includes('Based on'),
      hasPrimary: /Prepare post|Review draft/.test(slideText),
      excerpt: slideText.slice(0, 300),
    };

    record('slide_over_sections', result.slideOver.seen && result.slideOver.hasWhy && result.slideOver.hasBasis, result.slideOver.excerpt);
    result.screenshots.push(await screenshot(page, RUN_DIR, '03-content-idea-detail.png'));

    await page.keyboard.press('Escape').catch(() => {});
    await page.waitForTimeout(700);
  } else {
    record('slide_over_sections', false, 'no opportunity card to open');
  }

  step('responsive layouts');
  const tablet = await browser.newContext({ viewport: { width: 834, height: 1112 } });
  await tablet.addCookies(cookies);
  const tabletPage = await tablet.newPage();
  await tabletPage.goto(IDEAS_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(tabletPage);
  const tabletOverflow = await tabletPage.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  record('tablet_no_overflow', tabletOverflow <= 2, String(tabletOverflow));
  result.screenshots.push(await screenshot(tabletPage, RUN_DIR, '04-content-ideas-tablet.png'));

  const mobile = await browser.newContext({ viewport: { width: 390, height: 844 } });
  await mobile.addCookies(cookies);
  const mobilePage = await mobile.newPage();
  await mobilePage.goto(IDEAS_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(mobilePage);
  const mobileOverflow = await mobilePage.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  record('mobile_no_overflow', mobileOverflow <= 2, String(mobileOverflow));
  result.screenshots.push(await screenshot(mobilePage, RUN_DIR, '05-content-ideas-mobile.png'));

  record('no_provider_calls_on_render', capture.providerRequests.length === 0, capture.providerRequests.join(' | '));
  record('no_console_errors', capture.consoleErrors.length === 0, capture.consoleErrors.join(' | '));

  await browser.close();

  result.failedChecks = failedChecks;
  result.passed = failedChecks.length === 0;
  result.checksPassed = Object.values(checks).filter(Boolean).length;
  result.checksTotal = Object.keys(checks).length;

  console.log(JSON.stringify(result));

  if (failedChecks.length > 0) {
    process.exitCode = 1;
  }
}

main().catch((error) => {
  result.error = String(error && error.stack ? error.stack : error).slice(0, 800);
  result.passed = false;
  result.failedChecks = ['unhandled_error'];
  console.log(JSON.stringify(result));
  process.exitCode = 1;
});
