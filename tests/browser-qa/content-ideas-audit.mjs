// Step 29A — read-only browser verification of the Content Ideas workflow.
//
// Opens the canonical DEV Content Ideas page ("What to post next") with the
// private QA session and checks the customer-facing experience end to end:
// navigation rename, KISS columns, status tabs that match the database, the
// location filter, customer-visible search, the right slide-over, the
// Prepare/Review handoff and responsive layouts. It counts provider requests to
// prove that rendering the page and the slide-over makes zero AI calls, and it
// never publishes to Google or Facebook.
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { chromium } from 'playwright-core';
import { PROJECT_ROOT, SCREENSHOTS_DIR, ensureDirs, qaCredentials, screenshot, screenshotFull } from './common.mjs';

const BASE = 'https://dev.greplio.com';
const TENANT_UUID = '49d2c5a6-157a-406a-a547-84cc376fd2c8';
const DASH = `${BASE}/dashboard/${TENANT_UUID}`;
const IDEAS_URL = `${DASH}/content-ideas`;
const FILTER_LOCATION_ID = 30;
const FILTER_LOCATION_NAME = 'RoofTop at Exchange Place';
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
  tabs: [],
  defaultRows: [],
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
 * Canonical database expectations, produced by the application's own scopes so
 * the UI is compared against persisted state and never against the UI itself.
 */
function databaseExpectations() {
  return tinkerJson(`
$user = App\\Models\\User::query()->where('email', 'tomtoe6600@gmail.com')->first();
auth()->login($user);
Filament\\Facades\\Filament::setCurrentPanel(Filament\\Facades\\Filament::getPanel('dashboard'));
Filament\\Facades\\Filament::setTenant(App\\Models\\Tenant::find(2));
$page = App\\Filament\\Dashboard\\Pages\\ContentIdeas::class;
$tenantId = 2;
$ideas = App\\Models\\ContentIdea::query()->where('tenant_id', $tenantId)->get();
$perLocation = [];

foreach (App\\Models\\Location::query()->where('tenant_id', $tenantId)->orderBy('id')->get() as $location) {
    $rows = $ideas->where('location_id', $location->id);
    $active = $rows->whereIn('status', App\\Models\\ContentIdea::ACTIVE_STATUSES);

    $perLocation[] = [
        'location_id' => $location->id,
        'location' => $location->name,
        'active' => $active->count(),
        'post_next' => $rows->where('status', App\\Models\\ContentIdea::STATUS_POST_NEXT)->count(),
        'good_idea' => $rows->where('status', App\\Models\\ContentIdea::STATUS_GOOD_IDEA)->count(),
        'used' => $rows->where('status', App\\Models\\ContentIdea::STATUS_USED)->count(),
        'dismissed' => $rows->where('status', App\\Models\\ContentIdea::STATUS_DISMISSED)->count(),
        'retired' => $rows->where('status', App\\Models\\ContentIdea::STATUS_RETIRED)->count(),
        'titles' => $active->map(fn ($idea) => [
            'status' => $idea->status,
            'title' => $idea->title,
            'freshness' => $idea->freshness,
            'evidence' => array_map(fn ($item) => $item['label'] ?? '', (array) $idea->evidence_basis),
            'key_points' => count((array) $idea->key_points),
            'has_visual' => filled($idea->suggested_visual),
        ])->values()->all(),
    ];
}

$activeRows = $ideas->whereIn('status', App\\Models\\ContentIdea::ACTIVE_STATUSES);

echo 'QA_JSON:'.json_encode([
    'tab_counts' => $page::tabCounts(),
    'total' => $ideas->count(),
    'active_total' => $activeRows->count(),
    'max_active_per_location' => (int) collect($perLocation)->max('active'),
    'max_post_next_per_location' => (int) collect($perLocation)->max('post_next'),
    'duplicate_keys' => $ideas->groupBy(fn ($idea) => $idea->tenant_id.'|'.$idea->location_id.'|'.$idea->idea_key)
        ->filter(fn ($group) => $group->count() > 1)
        ->keys()
        ->values()
        ->all(),
    'duplicate_titles' => $activeRows->groupBy(fn ($idea) => $idea->location_id.'|'.mb_strtolower(trim($idea->title)))
        ->filter(fn ($group) => $group->count() > 1)
        ->keys()
        ->values()
        ->all(),
    'prepared_links' => $ideas->whereNotNull('prepared_as_post_id')->map(fn ($idea) => [
        'id' => $idea->id,
        'status' => $idea->status,
        'post_id' => (int) $idea->prepared_as_post_id,
    ])->values()->all(),
    'per_location' => $perLocation,
    'filter_location_active' => $activeRows->where('location_id', ${FILTER_LOCATION_ID})->count(),
    'filter_location_post_next' => $ideas->where('location_id', ${FILTER_LOCATION_ID})
        ->where('status', App\\Models\\ContentIdea::STATUS_POST_NEXT)
        ->count(),
    'filter_location_name' => App\\Models\\Location::query()->find(${FILTER_LOCATION_ID})?->name,
    'visual_assets' => (function () use ($ideas) {
        $resolver = app(App\\Services\\Greplio\\ContentIdeas\\ContentIdeaVisualGuidanceService::class);
        $states = ['REUSABLE_ASSET' => 0, 'REFERENCE_ONLY' => 0, 'NO_VERIFIED_ASSET' => 0];
        $falseReuse = 0;
        $perLocation = [];

        foreach ($ideas->whereIn('status', App\\Models\\ContentIdea::ACTIVE_STATUSES) as $idea) {
            $guidance = $resolver->resolve($idea);
            $states[$guidance->assetState] = ($states[$guidance->assetState] ?? 0) + 1;

            if ($guidance->assetState !== 'REUSABLE_ASSET' && str_contains(mb_strtolower($guidance->customerText), 'existing photo')) {
                $falseReuse++;
            }

            $perLocation[] = [
                'location_id' => $idea->location_id,
                'state' => $guidance->assetState,
                'reusable_asset_id' => $guidance->reusableAssetId,
            ];
        }

        return ['states' => $states, 'false_reuse_claims' => $falseReuse, 'per_location' => $perLocation];
    })(),
    'first_active_title' => $activeRows->where('location_id', ${FILTER_LOCATION_ID})->first()?->title
        ?? $activeRows->first()?->title,
    'first_active_location' => App\\Models\\Location::query()->find($activeRows->first()?->location_id)?->name,
]);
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

async function readTabs(page) {
  return page
    .locator('[role="tab"]')
    .evaluateAll((tabs) =>
      tabs.map((tab) => {
        const badge = tab.querySelector('[class*="fi-badge"]');

        return {
          label: (tab.textContent || '').replace(/\s+/g, ' ').trim(),
          badge: badge ? (badge.textContent || '').trim() : null,
          active: tab.className.toString().includes('fi-active'),
        };
      }),
    )
    .catch(() => []);
}

async function readRows(page) {
  return page
    .locator('table tbody tr')
    .evaluateAll((rows) =>
      rows.map((row) => ({
        text: (row.innerText || '').replace(/\s+/g, ' ').trim().slice(0, 400),
        cells: Array.from(row.querySelectorAll('td')).map((cell) =>
          (cell.innerText || '').replace(/\s+/g, ' ').trim().slice(0, 200),
        ),
      })),
    )
    .catch(() => []);
}

async function clickTab(page, label) {
  const tab = page.locator('[role="tab"]').filter({ hasText: label }).first();

  if (! (await tab.isVisible().catch(() => false))) {
    return false;
  }

  await tab.click({ timeout: 10000 }).catch(() => {});
  await waitFilament(page);
  /* The table re-renders asynchronously; give the row swap a moment to settle. */
  await page.waitForTimeout(1200);

  return true;
}

/**
 * Click the row of one location and return the slide-over text, or null when
 * the row is not visible.
 */
async function openRowFor(page, locationName) {
  const index = await page
    .locator('table tbody tr')
    .evaluateAll((rows, needle) => rows.findIndex((row) => (row.innerText || '').includes(needle)), locationName)
    .catch(() => -1);

  if (index < 0) {
    return null;
  }

  const row = page.locator('table tbody tr').nth(index);
  const reviewButton = row.locator('button:has-text("Review idea")').first();

  for (let attempt = 0; attempt < 2; attempt++) {
    if (await reviewButton.isVisible().catch(() => false)) {
      await reviewButton.click({ timeout: 15000 }).catch(() => {});
    } else {
      await row.click({ timeout: 15000 }).catch(() => {});
    }

    for (let poll = 0; poll < 12; poll++) {
      await page.waitForTimeout(500);
      const text = (await page.locator('body').innerText()).replace(/\s+/g, ' ');

      if (text.includes('Why this idea')) {
        return text;
      }
    }

    await page.keyboard.press('Escape').catch(() => {});
    await page.waitForTimeout(700);
  }

  return (await page.locator('body').innerText()).replace(/\s+/g, ' ');
}

async function visibleHeaders(page) {
  return page
    .locator('table.fi-ta-table thead th, .fi-ta-ctn table thead th')
    .evaluateAll((headers) =>
      headers
        .filter((th) => th.offsetParent !== null && getComputedStyle(th).display !== 'none')
        .map((th) => (th.innerText || '').replace(/\s+/g, ' ').trim())
        .filter((label) => label !== '' && label !== 'Action'),
    )
    .catch(() => []);
}

async function ensureFilterPanelOpen(page) {
  const field = locationSelect(page);

  if (await field.isVisible().catch(() => false)) {
    return true;
  }

  const trigger = page
    .locator('button[aria-label="Filter"], button.fi-ta-filters-trigger, button:has-text("Filter")')
    .first();

  for (let attempt = 0; attempt < 3; attempt += 1) {
    await trigger.click({ timeout: 10000 }).catch(() => {});
    await page.waitForTimeout(1000);

    if (await locationSelect(page).isVisible().catch(() => false)) {
      return true;
    }
  }

  return false;
}

function locationSelect(page) {
  /*
   * Filament renders the location filter as a native select whose id carries
   * the state-path suffix (tableFiltersForm.location_id.value).
   */
  return page
    .locator('select[id="tableFiltersForm.location_id.value"], select[id="tableFiltersForm.location_id"]')
    .first();
}

async function chooseLocationFilter(page, locationName) {
  if (! (await ensureFilterPanelOpen(page))) {
    return false;
  }

  const select = locationSelect(page);

  if (! (await select.count())) {
    return false;
  }

  await select.selectOption({ label: locationName }).catch(async () => {
    await select.selectOption({ label: locationName, force: true }).catch(() => {});
  });
  await page.waitForTimeout(800);

  const value = await select.inputValue().catch(() => '');
  const applyButton = page.getByRole('button', { name: /apply filters/i }).first();

  if (await applyButton.isVisible().catch(() => false)) {
    await applyButton.click({ timeout: 10000 }).catch(() => {});
  }

  await page.waitForTimeout(2500);
  await waitFilament(page);

  return value !== '';
}

async function tryCloseSlideOver(page) {
  const close = page.getByRole('button', { name: 'Close' }).first();

  if (await close.isVisible().catch(() => false)) {
    await close.click({ timeout: 8000 }).catch(() => {});
    await page.waitForTimeout(900);

    return;
  }

  /* Fallback: Filament slide-overs also close on Escape. */
  await page.keyboard.press('Escape').catch(() => {});
  await page.waitForTimeout(900);
}

const checks = result.checks;
const failedChecks = [];

function record(name, passed, detail = null) {
  checks[name] = passed;

  if (! passed) failedChecks.push(detail ? `${name}: ${detail}` : name);
}

function drawerExcerpt(text) {
  const at = text.indexOf('Why this idea');

  return at === -1 ? text.slice(0, 200) : text.slice(Math.max(0, at - 80), at + 200);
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
  page.on('console', (msg) => {
    if (msg.type() === 'error') capture.consoleErrors.push(msg.text().slice(0, 200));
  });

  step('opening content ideas');
  await page.goto(IDEAS_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);

  const bodyText = (await page.locator('body').innerText()).replace(/\s+/g, ' ');

  record('page_title', bodyText.includes('What to post next'), bodyText.slice(0, 200));
  record('subtitle', bodyText.includes('Greplio finds useful topics from your business, customers, and local context'));
  record('navigation_label', bodyText.includes('Content Ideas'));
  record('no_ideas_and_sources', ! bodyText.includes('Ideas & Sources'));
  record('no_tech_terms', ! FORBIDDEN_TECH_TERMS.some((term) => bodyText.toLowerCase().includes(term)));

  const headers = await visibleHeaders(page);
  result.headers = headers;
  record('columns', ['Location', 'What to post', 'Why this idea', 'Ready'].every((h) => headers.includes(h)), headers.join(' | '));

  result.tabs = await readTabs(page);
  const tabLabels = result.tabs.map((tab) => tab.label);
  record('tabs_present', ['Post next', 'More ideas', 'Used', 'Dismissed'].every((label) => tabLabels.some((t) => t.startsWith(label))), tabLabels.join(' | '));
  const defaultTab = result.tabs.find((tab) => tab.active);
  result.defaultTab = defaultTab || null;
  record('default_tab_post_next', Boolean(defaultTab && defaultTab.label.startsWith('Post next')), defaultTab?.label || 'none');

  result.defaultRows = await readRows(page);
  record('rows_visible', result.defaultRows.length > 0, String(result.defaultRows.length));
  record('row_action_label', result.defaultRows.some((row) => /Prepare post|Review draft/.test(row.text)));

  const db = result.db || {};
  const expectedPostNext = (db.tab_counts || {})['post_next'] ?? null;
  record('post_next_count_matches_db', expectedPostNext === null || result.defaultRows.length === expectedPostNext, `${result.defaultRows.length} vs ${expectedPostNext}`);
  record('max_active_per_location', (db.max_active_per_location ?? 0) <= 3, String(db.max_active_per_location));
  record('max_post_next_per_location', (db.max_post_next_per_location ?? 0) <= 1, String(db.max_post_next_per_location));
  record('no_duplicate_keys', ((db.duplicate_keys || []).length === 0), JSON.stringify(db.duplicate_keys || []));
  record('no_duplicate_titles', ((db.duplicate_titles || []).length === 0), JSON.stringify(db.duplicate_titles || []));

  const visual = db.visual_assets || { states: {}, false_reuse_claims: null };
  result.visualAssets = visual;
  record('visual_no_false_reuse_claims', (visual.false_reuse_claims ?? 1) === 0, String(visual.false_reuse_claims));
  record(
    'visual_states_cover_active_ideas',
    ((visual.states?.REUSABLE_ASSET ?? 0) + (visual.states?.REFERENCE_ONLY ?? 0) + (visual.states?.NO_VERIFIED_ASSET ?? 0)) === (db.active_total ?? -1),
    JSON.stringify(visual.states || {}),
  );

  const desktopShot = await screenshot(page, RUN_DIR, '01-content-ideas-desktop.png');
  result.screenshots.push(desktopShot);

  if (result.defaultRows.length > 0) {
    step('opening the row slide-over');

    /*
     * Filament renders each cell as a button; click the customer-visible
     * "Review idea" action so the slide-over always opens.
     */
    const firstRow = page.locator('table tbody tr').first();
    const reviewTrigger = firstRow.getByText('Review idea').first();

    if (await reviewTrigger.isVisible().catch(() => false)) {
      await reviewTrigger.click({ timeout: 15000 }).catch(() => {});
    } else {
      await firstRow.click({ timeout: 15000 }).catch(() => {});
    }

    await page.waitForTimeout(2000);

    const slideText = (await page.locator('body').innerText()).replace(/\s+/g, ' ');
    result.slideOver = {
      seen: slideText.includes('Why this idea'),
      hasWhatToPost: slideText.includes('What to post'),
      hasWhy: slideText.includes('Why this idea'),
      hasCover: slideText.includes('What the post should cover'),
      hasBasis: slideText.includes('Based on'),
      hasPrimary: /Prepare post|Review draft/.test(slideText),
      hasDismissOrBringBack: /Dismiss|Bring back/.test(slideText),
      excerpt: slideText.slice(0, 400),
    };

    record('slide_over_sections', result.slideOver.hasWhatToPost && result.slideOver.hasWhy && result.slideOver.hasCover && result.slideOver.hasBasis, result.slideOver.excerpt);
    record('slide_over_primary_action', result.slideOver.hasPrimary);
    record('slide_over_secondary_action', result.slideOver.hasDismissOrBringBack);

    const slideShot = await screenshot(page, RUN_DIR, '02-content-idea-slide-over.png');
    result.screenshots.push(slideShot);
    await tryCloseSlideOver(page);
  }

  step('searching');
  const search = page.locator('.fi-ta-ctn input[type="search"]').first();

  if (await search.isVisible().catch(() => false)) {
    const term = db.filter_location_name || FILTER_LOCATION_NAME;
    const expectedSearch = db.filter_location_post_next ?? 1;
    let searched = [];

    /* Livewire can morph the toolbar while it settles: keep the value and poll. */
    for (let poll = 0; poll < 12; poll++) {
      if ((await search.inputValue().catch(() => '')) !== term) {
        await search.fill(term).catch(() => {});
      }

      await page.waitForTimeout(500);
      searched = await readRows(page);

      if (searched.length === expectedSearch) {
        break;
      }
    }

    result.searchTerm = term;
    result.searchRows = searched.length;
    record(
      'search_filters_rows',
      searched.length === expectedSearch && searched.every((row) => row.text.includes(term)),
      `${searched.length} of ${result.defaultRows.length} (expected ${expectedSearch})`,
    );
    await search.fill('');
    await waitFilament(page);
  } else {
    record('search_filters_rows', false, 'search input not visible');
  }

  step('used and dismissed tabs');
  const tabCounts = db.tab_counts || {};

  if (await clickTab(page, 'Used')) {
    const usedRows = await readRows(page);
    result.usedRows = usedRows.length;
    record('used_tab_rows', usedRows.length === (tabCounts.used ?? 0), `${usedRows.length} vs ${tabCounts.used ?? 0}`);
    const usedShot = await screenshot(page, RUN_DIR, '06-content-ideas-used-tab.png');
    result.screenshots.push(usedShot);
  } else {
    record('used_tab_rows', false, 'Used tab not clickable');
  }

  if (await clickTab(page, 'Dismissed')) {
    const dismissedRows = await readRows(page);
    result.dismissedRows = dismissedRows.length;
    record('dismissed_tab_rows', dismissedRows.length === (tabCounts.dismissed ?? 0), `${dismissedRows.length} vs ${tabCounts.dismissed ?? 0}`);
    const dismissedShot = await screenshot(page, RUN_DIR, '07-content-ideas-dismissed-tab.png');
    result.screenshots.push(dismissedShot);
  } else {
    record('dismissed_tab_rows', false, 'Dismissed tab not clickable');
  }

  await clickTab(page, 'Post next');

  step('location drawers');
  await page.goto(IDEAS_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);
  const dentalLocation = (db.per_location || []).find((entry) => /dental/i.test(entry.location || ''));
  const dentalActive = dentalLocation ? dentalLocation.active : null;
  const dentalText = await openRowFor(page, 'Dental Clinic');

  if (dentalText) {
    record(
      'dental_drawer',
      dentalText.includes('Why this idea') && /Prepare post|Review draft/.test(dentalText) && dentalText.includes('Based on'),
      drawerExcerpt(dentalText),
    );
    const dentalShot = await screenshot(page, RUN_DIR, '08-content-ideas-dental-drawer.png');
    result.screenshots.push(dentalShot);
  } else if (dentalActive === 0) {
    /*
     * Step 34B — a location with no supported opportunity must honestly show
     * MONITORING. Verify the customer-visible empty state instead of a drawer.
     */
    const search = page.locator('.fi-ta-ctn input[type="search"]').first();
    let monitoringText = '';

    if (await search.isVisible().catch(() => false)) {
      for (let poll = 0; poll < 12; poll++) {
        if ((await search.inputValue().catch(() => '')) !== 'Dental Clinic') {
          await search.fill('Dental Clinic').catch(() => {});
        }

        await page.waitForTimeout(500);
        monitoringText = (await page.locator('body').innerText()).replace(/\s+/g, ' ');

        if (/No strong new idea right now|Nothing to post yet|keep looking/.test(monitoringText)) {
          break;
        }
      }

      await search.fill('').catch(() => {});
      await waitFilament(page);
    }

    result.dentalMonitoring = monitoringText.slice(0, 400);
    record(
      'dental_drawer',
      dentalActive === 0 && /No strong new idea right now|Nothing to post yet|keep looking/.test(monitoringText),
      result.dentalMonitoring,
    );

    const dentalShot = await screenshot(page, RUN_DIR, '08-content-ideas-monitoring.png');
    result.screenshots.push(dentalShot);
  } else {
    record('dental_drawer', false, 'Dental Clinic row not found');
  }

  /* "Ber" matches only Berăria Veche and keeps this file ASCII-safe. */
  await page.goto(IDEAS_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);
  const barText = await openRowFor(page, 'Ber');

  if (barText) {
    record('bar_drawer', barText.includes('Why this idea') && /Prepare post|Review draft/.test(barText), drawerExcerpt(barText));
    const barShot = await screenshot(page, RUN_DIR, '09-content-ideas-bar-drawer.png');
    result.screenshots.push(barShot);
  } else {
    const barShot = await screenshot(page, RUN_DIR, '09-content-ideas-bar-drawer.png');
    result.screenshots.push(barShot);
    record('bar_drawer', false, 'bar row not found');
  }

  /* Leave the drawer behind before the filter/search state checks. */
  await page.goto(IDEAS_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);

  step('filtering by location');
  const filtered = await chooseLocationFilter(page, (db.filter_location_name || FILTER_LOCATION_NAME));

  if (filtered) {
    const rows = await readRows(page);
    /* The default tab is "Post next", so the filtered view shows that tab. */
    const expected = db.filter_location_post_next ?? null;
    result.filterRows = rows.length;
    record('location_filter', rows.length === expected && rows.every((row) => row.text.includes((db.filter_location_name || FILTER_LOCATION_NAME))), `${rows.length} vs ${expected}`);
    const filterShot = await screenshot(page, RUN_DIR, '03-content-ideas-location-filter.png');
    result.screenshots.push(filterShot);
  } else {
    record('location_filter', false, 'filter panel unavailable');
  }

  step('tablet + mobile');
  const tablet = await browser.newContext({ viewport: { width: 834, height: 1112 } });
  await tablet.addCookies(cookies);
  const tabletPage = await tablet.newPage();
  await tabletPage.goto(IDEAS_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(tabletPage);
  const tabletShot = await screenshotFull(tabletPage, RUN_DIR, '04-content-ideas-tablet.png');
  result.screenshots.push(tabletShot);
  const tabletOverflow = await tabletPage.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 2);
  record('tablet_no_overflow', ! tabletOverflow);

  const mobile = await browser.newContext({ viewport: { width: 390, height: 844 } });
  await mobile.addCookies(cookies);
  const mobilePage = await mobile.newPage();
  await mobilePage.goto(IDEAS_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(mobilePage);
  const mobileShot = await screenshotFull(mobilePage, RUN_DIR, '05-content-ideas-mobile.png');
  result.screenshots.push(mobileShot);
  const mobileOverflow = await mobilePage.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 2);
  record('mobile_no_overflow', ! mobileOverflow);

  result.providerRequests = capture.providerRequests;
  result.consoleErrors = capture.consoleErrors;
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
  console.log(JSON.stringify(result));
  process.exitCode = 1;
});
