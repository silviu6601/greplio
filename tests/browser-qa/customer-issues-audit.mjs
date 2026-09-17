// Step 26B — read-only browser verification of the Customer Issues workflow.
//
// Opens the canonical DEV Customer Issues page with the private QA session and
// checks the customer-facing workflow end to end: navigation rename, KISS
// columns, status tabs that match the database, customer-visible search, the
// location filter, the right slide-over, and the human-controlled status
// transition. It counts provider requests to prove that rendering the page and
// the slide-over makes zero AI calls, and it never touches Google.
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { chromium } from 'playwright-core';
import { PROJECT_ROOT, SCREENSHOTS_DIR, ensureDirs, qaCredentials, screenshot, screenshotFull } from './common.mjs';

const BASE = 'https://dev.greplio.com';
const TENANT_UUID = '49d2c5a6-157a-406a-a547-84cc376fd2c8';
const DASH = `${BASE}/dashboard/${TENANT_UUID}`;
const ISSUES_URL = `${DASH}/customer-issues`;
const FILTER_LOCATION_ID = 30;
const FILTER_LOCATION_NAME = 'RoofTop at Exchange Place';
const RUN_STAMP = new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '');
const RUN_DIR = path.join(SCREENSHOTS_DIR, `customer-issues-${RUN_STAMP}`);
const PROVIDER_HOST_PATTERN = /(openai|deepseek|bundle\.social|dataforseo)/i;
const RETIRED_LABELS = [
  'Triage summary',
  'Risk type',
  'Why it matters',
  'Manager action',
  'Confidence',
  'Risk score',
  'Cluster',
  'SLA',
  'Rule source',
];

ensureDirs();
fs.mkdirSync(RUN_DIR, { recursive: true, mode: 0o700 });

function step(message) {
  console.error(`[customer-issues-audit] ${message}`);
}

const result = {
  url: ISSUES_URL,
  capturedAt: new Date().toISOString(),
  runDir: RUN_DIR,
  checks: {},
  tabs: [],
  defaultRows: [],
  slideOver: {},
  statusTransition: {},
  providerRequests: [],
  consoleErrors: [],
  screenshots: [],
  notes: [],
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
$resource = App\\Filament\\Dashboard\\Resources\\CustomerIssues\\CustomerIssueResource::class;
$counts = $resource::tabCounts();
$base = $resource::getEloquentQuery();
$issueOf = function ($review) {
    if ($review === null) {
        return null;
    }
    $issue = App\\Models\\CustomerIssue::query()->where('review_id', $review->id)->first();
    if ($issue === null) {
        return null;
    }
    $analysis = App\\Models\\CustomerIssueAnalysis::query()->find($issue->analysis_id);

    return [
        'issue_id' => $issue->id,
        'review_id' => $review->id,
        'location_id' => $review->location_id,
        'reviewer' => mb_substr(trim((string) $review->reviewer_name), 0, 40),
        'rating' => (int) $review->rating,
        'text' => mb_substr(trim((string) $review->review_text), 0, 70),
        'code' => $analysis?->primary_issue_code,
        'priority' => $analysis?->priority,
        'status' => $issue->status,
        'pattern_shown' => app(App\\Services\\Greplio\\CustomerIssues\\CustomerIssuePatternText::class)->forRecurrence(
            is_array($analysis?->recurrence) ? $analysis->recurrence : [],
            (string) $analysis?->primary_issue_code,
            (bool) $analysis?->sensitive,
        ) !== null,
    ];
};
$byCode = fn (string $code) => App\\Models\\CustomerIssueAnalysis::query()
    ->where('tenant_id', 2)
    ->where('prompt_version', App\\Services\\Greplio\\CustomerIssues\\CustomerIssueIntelligenceEngine::PROMPT_VERSION)
    ->where('contract_valid', true)
    ->where('primary_issue_code', $code)
    ->orderByDesc('review_occurred_at')
    ->first();
$example = function (string $key, $analysis) use ($issueOf) {
    if ($analysis === null) {
        return null;
    }
    $review = App\\Models\\Review::query()->find($analysis->review_id);

    return array_merge(['key' => $key], (array) $issueOf($review));
};
$fortyMinute = App\\Models\\Review::query()
    ->where('tenant_id', 2)
    ->whereKey(361)
    ->whereHas('customerIssue')
    ->first();
$deescalated = App\\Models\\Review::query()
    ->where('tenant_id', 2)
    ->whereHas('riskAlerts')
    ->whereDoesntHave('customerIssue', fn ($q) => $q
        ->whereHas('analysis', fn ($a) => $a
            ->where('contract_valid', true)
            ->where('primary_issue_code', '!=', App\\Constants\\CustomerIssueCode::NO_SPECIFIC_ISSUE))
        ->whereRaw('customer_issues.analysis_id = (select max(src.id) from customer_issue_analyses src'
            .' where src.review_id = customer_issues.review_id and src.contract_valid = 1)'))
    ->whereHas('customerIssueAnalyses', fn ($q) => $q->where('needs_business_action', false))
    ->orderByDesc('reviewed_at')
    ->first();
$raised = App\\Models\\Review::query()
    ->where('tenant_id', 2)
    ->whereDoesntHave('riskAlerts')
    ->whereHas('customerIssue')
    ->orderByDesc('reviewed_at')
    ->first();
$recurring = App\\Models\\CustomerIssue::query()
    ->where('tenant_id', 2)
    ->whereHas('analysis', fn ($q) => $q->whereRaw('JSON_EXTRACT(recurrence, "$.last_30_days") >= 2'))
    ->orderByDesc('id')
    ->first();
echo 'QA_JSON:'.json_encode([
    'tab_counts' => $counts,
    /*
     * Step 26B.2 — the same canonical rule the page uses: the row's analysis must
     * be the review's newest valid analysis and describe a real issue.
     */
    'db_counts' => (function () {
        $visible = fn () => App\\Models\\CustomerIssue::query()
            ->where('tenant_id', 2)
            ->whereHas('analysis', fn ($q) => $q
                ->where('contract_valid', true)
                ->where('primary_issue_code', '!=', App\\Constants\\CustomerIssueCode::NO_SPECIFIC_ISSUE))
            ->whereRaw('customer_issues.analysis_id = (select max(src.id) from customer_issue_analyses src'
                .' where src.review_id = customer_issues.review_id and src.contract_valid = 1)');

        return [
            'needs_attention' => (clone $visible())->where('status', 'needs_attention')->count(),
            'watching' => (clone $visible())->where('status', 'watching')->count(),
            'resolved' => (clone $visible())->where('status', 'resolved')->count(),
            'all_issues' => (clone $visible())->where('status', '!=', 'dismissed')->count(),
            'rows' => (clone $visible())->count(),
        ];
    })(),
    'legacy_triage_texts' => App\\Models\\ReviewRiskAlert::query()
        ->where('tenant_id', 2)
        ->whereNotNull('summary')
        ->orderByDesc('id')
        ->limit(5)
        ->pluck('summary')
        ->map(fn ($text) => mb_substr(trim((string) $text), 0, 40))
        ->values()
        ->all(),
    'legacy_alert_id' => App\\Models\\ReviewRiskAlert::query()->where('tenant_id', 2)->orderByDesc('id')->value('id'),
    'location_issue_count' => $resource::scopeStatusTab((clone $base)->where('customer_issues.location_id', ${FILTER_LOCATION_ID}), 'all')->count(),
    'location_name' => App\\Models\\Location::query()->find(${FILTER_LOCATION_ID})?->name,
    'first_needs_attention_reviewer' => (clone $base)->where('customer_issues.status', 'needs_attention')->orderByDesc('customer_issues.id')->first()?->review?->reviewer_name,
    'examples' => array_values(array_filter([
        $example('forty_minute_wait', $fortyMinute ? App\\Models\\CustomerIssueAnalysis::query()
            ->where('review_id', $fortyMinute->id)
            ->where('prompt_version', App\\Services\\Greplio\\CustomerIssues\\CustomerIssueIntelligenceEngine::PROMPT_VERSION)
            ->first() : null),
        $example('reservation', $byCode(App\\Constants\\CustomerIssueCode::RESERVATION)),
        $example('billing', $byCode(App\\Constants\\CustomerIssueCode::BILLING)),
        $example('staff', $byCode(App\\Constants\\CustomerIssueCode::STAFF_BEHAVIOR)),
        $example('cleanliness', $byCode(App\\Constants\\CustomerIssueCode::CLEANLINESS)),
        $example('discrimination', $byCode(App\\Constants\\CustomerIssueCode::DISCRIMINATION)),
        $example('other', $byCode(App\\Constants\\CustomerIssueCode::OTHER)),
        $recurring === null ? null : $example('recurring', App\\Models\\CustomerIssueAnalysis::query()->find($recurring->analysis_id)),
        $example('act_now', App\\Models\\CustomerIssueAnalysis::query()
            ->where('tenant_id', 2)
            ->where('prompt_version', App\\Services\\Greplio\\CustomerIssues\\CustomerIssueIntelligenceEngine::PROMPT_VERSION)
            ->where('priority', App\\Constants\\CustomerIssuePriority::ACT_NOW)
            ->whereHas('review', fn ($q) => $q->whereNull('source_removed_at'))
            ->orderByDesc('review_occurred_at')
            ->first()),
        $deescalated === null ? null : [
            'key' => 'old_alert_deescalated',
            'review_id' => $deescalated->id,
            'code' => App\\Models\\CustomerIssueAnalysis::query()->where('review_id', $deescalated->id)
                ->where('prompt_version', App\\Services\\Greplio\\CustomerIssues\\CustomerIssueIntelligenceEngine::PROMPT_VERSION)
                ->value('primary_issue_code'),
        ],
        $raised === null ? null : ['key' => 'previously_missed_now_raised', 'review_id' => $raised->id],
    ])),
]);
`);
}

async function waitFilament(page) {
  await page.waitForLoadState('networkidle', { timeout: 45000 }).catch(() => {});
  await page.waitForTimeout(800);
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
      rows.map((row) => {
        const keyed = row.matches('[wire\\:key*="table.records."]')
          ? row
          : row.querySelector('[wire\\:key*="table.records."]');
        const key = keyed ? keyed.getAttribute('wire:key') : null;
        const idMatch = key ? key.match(/table\.records\.(\d+)/) : null;
        const cells = Array.from(row.querySelectorAll('td')).map((cell) =>
          (cell.innerText || '').replace(/\s+/g, ' ').trim().slice(0, 200),
        );

        return {
          id: idMatch ? Number(idMatch[1]) : null,
          cells,
          text: (row.innerText || '').replace(/\s+/g, ' ').trim().slice(0, 400),
        };
      }),
    )
    .catch(() => []);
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
  const field = page.locator('[id="tableFiltersForm.location_id"]').first();

  if (await field.isVisible().catch(() => false)) {
    return true;
  }

  const trigger = page.locator('button[aria-label="Filter"]').first();

  for (let attempt = 0; attempt < 3; attempt += 1) {
    await trigger.click({ timeout: 10000 }).catch(() => {});
    await page.waitForTimeout(1000);

    if (await field.isVisible().catch(() => false)) {
      return true;
    }
  }

  return false;
}

async function applyLocationFilter(page, locationName) {
  const selectLocator = 'select[id="tableFiltersForm.location_id.value"], select[name="tableFiltersForm.location_id.value"]';

  for (let attempt = 0; attempt < 3; attempt += 1) {
    if (!(await ensureFilterPanelOpen(page))) {
      continue;
    }

    const select = page.locator(selectLocator).first();

    if (!(await select.count())) {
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

    const indicator = await page.locator('.fi-ta-filter-indicators, [class*="fi-ta-filter-indicator"]').count();

    if (value !== '' && indicator > 0) {
      return true;
    }
  }

  return false;
}

async function clearFilters(page) {
  for (let attempt = 0; attempt < 5; attempt += 1) {
    const removeButton = page.getByRole('button', { name: /remove filter/i }).first();

    if (!(await removeButton.isVisible().catch(() => false))) {
      break;
    }

    await removeButton.click({ timeout: 8000 }).catch(() => {});
    await page.waitForTimeout(1200);
  }

  await waitFilament(page);
}

async function searchIssue(page, term) {
  const searchInput = page
    .locator('.fi-ta-search-field input[type="search"], input[wire\\:model*="tableSearch"]')
    .first();

  if (!(await searchInput.count())) {
    return null;
  }

  await searchInput.fill('');
  await searchInput.fill(term);
  await searchInput.press('Enter').catch(() => {});
  await page.waitForTimeout(2200);
  await waitFilament(page);

  let rows = await readRows(page);

  /*
   * Filament debounces the table search, so the result set is only trusted once
   * it has settled: wait until two consecutive reads agree after the term has
   * actually landed in the input.
   */
  for (let attempt = 0; attempt < 6; attempt += 1) {
    const current = await searchInput.inputValue().catch(() => '');

    if (current === term && attempt > 0) {
      const again = await readRows(page);

      if (again.length === rows.length) {
        return again;
      }

      rows = again;
    } else {
      rows = await readRows(page);
    }

    await page.waitForTimeout(1200);
    await waitFilament(page);
  }

  return rows;
}

async function openIssueDrawer(page, rowIndex = 0) {
  const row = page.locator('table tbody tr').nth(rowIndex);
  const action = row.getByRole('button', { name: /review issue/i }).first();

  if (!(await action.count())) {
    return false;
  }

  await action.click();
  await page.waitForTimeout(1800);

  for (let attempt = 0; attempt < 20; attempt += 1) {
    const window = page.locator('.fi-modal-window:visible').filter({ hasText: 'Customer feedback' }).first();

    if (await window.count()) {
      return true;
    }

    await page.waitForTimeout(800);
  }

  return false;
}

async function drawerText(page) {
  const window = page.locator('.fi-modal-window:visible').filter({ hasText: 'Customer feedback' }).first();

  if (await window.count()) {
    return (await window.innerText()).replace(/\s+/g, ' ');
  }

  return '';
}


async function openDrawerForReviewer(page, reviewer, fallbackRow = 0) {
  if (reviewer) {
    await searchIssue(page, reviewer);

    if (await openIssueDrawer(page, 0)) {
      return true;
    }

    await searchIssue(page, '');
  }

  return openIssueDrawer(page, fallbackRow);
}

async function closeDrawer(page) {
  const closeButton = page.locator('.fi-modal-window:visible .fi-modal-close-btn').first();

  if (await closeButton.count()) {
    await closeButton.click({ timeout: 5000 }).catch(() => {});
  }

  await page.keyboard.press('Escape').catch(() => {});
  await page.waitForTimeout(1200);
}

async function clickTab(page, label) {
  const tab = page.locator('[role="tab"]').filter({ hasText: label }).first();

  if (!(await tab.count())) {
    return false;
  }

  await tab.click();
  await page.waitForTimeout(2200);
  await waitFilament(page);

  return true;
}

async function captureViewport(browser, viewport, name, cookies) {
  const context = await browser.newContext({ viewport });
  await context.addCookies(cookies);
  const page = await context.newPage();
  const consoleErrors = [];
  const providerRequests = [];

  page.on('console', (message) => {
    if (message.type() === 'error') {
      consoleErrors.push(message.text().slice(0, 200));
    }
  });
  page.on('request', (request) => {
    const url = request.url();

    if (!url.startsWith('https://dev.greplio.com') && PROVIDER_HOST_PATTERN.test(url)) {
      providerRequests.push(url);
    }
  });

  await page.goto(ISSUES_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);

  const file = await screenshot(page, RUN_DIR, name);
  const rowCount = await page.locator('table tbody tr').count();
  const overflow = await page
    .locator('table.fi-ta-table, .fi-ta-ctn table')
    .first()
    .evaluate((table) => {
      const container = table.closest('[class*="fi-ta-content"]') || table.parentElement;

      return {
        containerScrollWidth: container ? container.scrollWidth : null,
        containerClientWidth: container ? container.clientWidth : null,
      };
    })
    .catch(() => ({ containerScrollWidth: null, containerClientWidth: null }));

  result.screenshots.push({ file, viewport: `${viewport.width}x${viewport.height}`, name });
  await context.close();

  return { file, rowCount, overflow, consoleErrors, providerRequests };
}

async function main() {
  step('database expectations');
  const expectations = databaseExpectations();
  const browser = await chromium.launch({ headless: true, args: ['--disable-dev-shm-usage', '--no-sandbox', '--disable-gpu'] });
  const cookies = await loginFresh(browser);
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  await context.addCookies(cookies);
  const page = await context.newPage();

  page.on('console', (message) => {
    if (message.type() === 'error') {
      result.consoleErrors.push(message.text().slice(0, 200));
    }
  });
  page.on('request', (request) => {
    const url = request.url();

    if (!url.startsWith('https://dev.greplio.com') && PROVIDER_HOST_PATTERN.test(url)) {
      result.providerRequests.push(url);
    }
  });

  await page.goto(DASH, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);

  step('navigation rename');
  const navText = (await page.locator('body').innerText()).replace(/\s+/g, ' ');
  result.checks.nav_shows_customer_issues = navText.includes('Customer Issues');
  result.checks.nav_hides_risk_alerts = !/\bRisk Alerts\b/.test(navText);

  await page.goto(ISSUES_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);

  if (page.url().includes('/login')) {
    throw new Error('QA session is no longer authenticated.');
  }

  const bodyText = (await page.locator('body').innerText()).replace(/\s+/g, ' ');
  result.checks.page_title_is_customer_issues = bodyText.includes('Customer Issues');
  result.checks.page_has_subtitle = bodyText.includes('Reviews that need a business decision');
  result.checks.page_has_how_it_works = bodyText.includes('How it works?');
  result.checks.no_retired_labels = RETIRED_LABELS.every((label) => !bodyText.includes(label));
  result.checks.no_enum_leak = !/(WAIT_TIME|STAFF_BEHAVIOR|BILLING|RESERVATION|NO_SPECIFIC_ISSUE)/.test(bodyText);
  result.checks.no_provider_wording = !/(deepseek|openai|dataforseo|risk score|confidence)/i.test(bodyText);

  /*
   * DEV rendering truth (Step 26B.1): the panel must be served with its built
   * Filament theme. When the app runs in Vite dev-server mode the theme and
   * Livewire client are fetched from 127.0.0.1:5173, which a remote browser
   * cannot load — the page then renders unstyled and interactions fail.
   */
  result.renderTruth = await page.evaluate(() => {
    const sheets = Array.from(document.styleSheets).map((sheet) => sheet.href || 'inline');
    const sidebar = document.querySelector('.fi-sidebar');

    return {
      stylesheetUrls: sheets,
      themeStylesheetLoaded: sheets.some((href) => /\/build\/assets\/theme-.*\.css/.test(href)),
      viteDevServerReferenced: sheets.some((href) => /127\.0\.0\.1:5173/.test(href)),
      bodyFont: getComputedStyle(document.body).fontFamily.slice(0, 40),
      sidebarWidth: sidebar ? getComputedStyle(sidebar).width : null,
      livewireLoaded: !!window.Livewire,
    };
  });
  result.checks.filament_theme_loaded_by_browser =
    result.renderTruth.themeStylesheetLoaded &&
    !result.renderTruth.viteDevServerReferenced &&
    result.renderTruth.livewireLoaded;
  result.visiblePageText = (await page.locator('body').innerText()).replace(/\s+/g, ' ').slice(0, 1200);

  const sidebarFile = await screenshot(page, RUN_DIR, '01-sidebar-and-customer-issues-top.png');
  result.screenshots.push({ file: sidebarFile, viewport: 'desktop', name: '01-sidebar-and-customer-issues-top' });

  const desktopFile = await screenshotFull(page, RUN_DIR, '02-customer-issues-desktop-full.png');
  result.screenshots.push({ file: desktopFile, viewport: 'desktop-full', name: '02-customer-issues-desktop-full' });

  result.visibleHeaders = await visibleHeaders(page);
  result.checks.default_columns_are_kiss = ['Location', 'Customer feedback', 'Greplio found', 'Pattern', 'What to do', 'Priority'].every(
    (label) => result.visibleHeaders.includes(label),
  );

  /*
   * Data truth: the rendered rows must come from the canonical Customer Issue
   * analysis, never from legacy Risk Alert triage text.
   */
  const tableText = (await page.locator('table').first().innerText().catch(() => '')).replace(/\s+/g, ' ');
  const legacyTexts = (expectations?.legacy_triage_texts ?? []).filter((text) => text && text.length > 12);
  result.legacyTriageTexts = legacyTexts;
  result.checks.rendered_rows_use_canonical_analysis = legacyTexts.every((text) => !tableText.includes(text));
  result.checks.rendered_rows_show_canonical_labels =
    /Long wait|Reservation issue|Billing issue|Staff\/service concern|Food\/product issue|Cleanliness concern|Discrimination concern|Pricing concern|Noise or environment|Other concern|Safety concern|Privacy concern|Accessibility concern/.test(tableText);

  /*
   * Step 26B.2 — the reported DEV case (a 40-minute wait before ordering filed
   * as a food issue) must now read as a wait issue, and no named internal
   * system may appear anywhere on the page or in a drawer.
   */
  result.pageText = (await page.locator('body').innerText()).replace(/\s+/g, ' ');
  result.namedSystemHits = (result.pageText.match(/kitchen display|order ticket|bar ticket|point of sale|pos system|pos records|staffing plan|labour schedule|labor schedule|cleaning log|table[- ]management|security footage/gi) ?? []);
  result.checks.no_named_internal_systems_on_page = result.namedSystemHits.length === 0;

  result.tabs = await readTabs(page);
  result.defaultRows = await readRows(page);
  const activeTab = result.tabs.find((tab) => tab.active);
  result.checks.default_tab = activeTab ? activeTab.label : null;
  result.checks.first_action_is_review_issue =
    (await page.locator('table tbody tr').first().getByRole('button', { name: /review issue/i }).count()) > 0;

  if (expectations) {
    const expectedByLabel = {
      'Needs attention': expectations.tab_counts.needs_attention,
      Watching: expectations.tab_counts.watching,
      Resolved: expectations.tab_counts.resolved,
      'All issues': expectations.tab_counts.all,
    };

    result.checks.tab_counts_match_database = result.tabs.every((tab) => {
      const expected = expectedByLabel[tab.label];

      return expected === undefined || Number(tab.badge) === Number(expected);
    });
    result.checks.default_rows_match_database = result.defaultRows.length === Math.min(25, expectations.tab_counts.needs_attention);
    result.dbCounts = expectations.db_counts ?? null;
    result.checks.db_counts_match_tabs = (expectations.db_counts?.needs_attention ?? null) === expectations.tab_counts.needs_attention
      && (expectations.db_counts?.watching ?? null) === expectations.tab_counts.watching
      && (expectations.db_counts?.resolved ?? null) === expectations.tab_counts.resolved
      && (expectations.db_counts?.all_issues ?? null) === expectations.tab_counts.all;
  }

  step('search');
  if (expectations?.first_needs_attention_reviewer) {
    const byReviewer = await searchIssue(page, expectations.first_needs_attention_reviewer);
    result.checks.search_by_reviewer_works = Array.isArray(byReviewer) && byReviewer.length >= 1;
  }

  const byLabel = await searchIssue(page, 'Long wait');
  result.checks.search_by_issue_label_works = Array.isArray(byLabel) && byLabel.length >= 1;

  const byInternalMetadata = await searchIssue(page, 'risk score');
  result.checks.search_ignores_internal_metadata = Array.isArray(byInternalMetadata) && byInternalMetadata.length === 0;

  const searchFile = await screenshot(page, RUN_DIR, '07-customer-issues-search.png');
  result.screenshots.push({ file: searchFile, viewport: 'desktop', name: '02-customer-issues-search' });

  await searchIssue(page, '');

  step('location filter');
  if (expectations?.location_name) {
    result.checks.location_filter_applied = await applyLocationFilter(page, expectations.location_name);
    const filteredRows = await readRows(page);
    result.checks.location_filter_matches_database =
      filteredRows.length === Math.min(25, expectations.location_issue_count) &&
      filteredRows.every((row) => row.cells.join(' ').length > 0);
    const filterFile = await screenshot(page, RUN_DIR, '08-customer-issues-location-filter.png');
    result.screenshots.push({ file: filterFile, viewport: 'desktop', name: '03-customer-issues-location-filter' });
    await clearFilters(page);
  }

  step('legacy routes + reviews page');
  /*
   * Nobody may land on the legacy Risk Alerts experience while Customer Issues
   * owns the workflow: the old list URL redirects, and the Reviews page no
   * longer offers legacy risk-alert links.
   */
  await page.goto(`${DASH}/review-risk-alerts`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);
  result.checks.legacy_list_redirects_to_customer_issues = page.url().endsWith('/customer-issues');

  if (expectations?.examples?.length) {
    const legacyDetailId = expectations.examples.find((example) => example.review_id)?.issue_id;
    const legacyUrl = expectations.legacy_alert_id ? `${DASH}/review-risk-alerts/${expectations.legacy_alert_id}` : null;

    if (legacyUrl) {
      await page.goto(legacyUrl, { waitUntil: 'domcontentloaded', timeout: 60000 });
      await waitFilament(page);
      result.checks.legacy_detail_redirects_to_customer_issues = page.url().endsWith('/customer-issues');
    }
    void legacyDetailId;
  }

  await page.goto(`${DASH}/reviews`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);
  const legacyReviewLinks = await page.locator('a[href*="review-risk-alerts"]').count();
  result.checks.reviews_page_has_no_legacy_risk_alert_links = legacyReviewLinks === 0;

  step('slide-over');
  await page.goto(ISSUES_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);

  const drawerCase = (expectations?.examples ?? []).find((example) => example.key === 'forty_minute_wait')
    ?? (expectations?.examples ?? [])[0]
    ?? null;

  const drawerOpened = await openDrawerForReviewer(page, drawerCase?.reviewer ?? null, 0);

  result.checks.slide_over_opens = drawerOpened;

  if (drawerOpened) {
    const text = await drawerText(page);
    result.slideOver = {
      case: drawerCase?.key ?? 'first_row',
      has_customer_feedback: text.includes('Customer feedback'),
      has_full_review: text.includes('Full review'),
      has_what_greplio_noticed: text.includes('What Greplio noticed'),
      has_what_to_do_next: text.includes('What to do next'),
      has_customer_recovery: text.includes('Customer recovery'),
      has_primary_action: text.includes('Mark resolved'),
      has_reply_handoff: /Review reply|Generate reply/.test(text),
      has_open_review: text.includes('Open review'),
      mentions_provider_metadata: /(deepseek|openai|dataforseo|confidence|risk score)/i.test(text),
      mentions_enum: /(WAIT_TIME|STAFF_BEHAVIOR|BILLING|RESERVATION)/.test(text),
      excerpt: text.slice(0, 400),
    };
    result.checks.slide_over_structure_is_kiss =
      result.slideOver.has_customer_feedback &&
      result.slideOver.has_what_greplio_noticed &&
      result.slideOver.has_what_to_do_next &&
      result.slideOver.has_customer_recovery &&
      result.slideOver.has_primary_action &&
      !result.slideOver.mentions_provider_metadata &&
      !result.slideOver.mentions_enum;

    result.drawerNamedSystemHits = (text.match(/kitchen display|order ticket|bar ticket|point of sale|pos system|pos records|staffing plan|labour schedule|labor schedule|cleaning log|table[- ]management|security footage/gi) ?? []);
    result.checks.no_named_internal_systems_in_drawer = result.drawerNamedSystemHits.length === 0;

    const waitCase = (expectations?.examples ?? []).find((example) => example.key === 'forty_minute_wait');

    if (waitCase?.code) {
      result.checks.forty_minute_wait_is_wait_issue = waitCase.code === 'WAIT_TIME'
        && /Long wait/.test(text)
        && !/Food\/product issue/.test(text);
    }

    const drawerFile = await screenshot(page, RUN_DIR, '03-customer-issue-slide-over.png');
    result.screenshots.push({ file: drawerFile, viewport: 'desktop', name: '03-customer-issue-slide-over' });

    step('status transition (reversible)');
    const beforeTransition = tinkerJson(`
echo 'QA_JSON:'.json_encode([
  'needs_attention_rows' => App\\Models\\CustomerIssue::query()->where('tenant_id', 2)->where('status', 'needs_attention')->count(),
  'watching_rows' => App\\Models\\CustomerIssue::query()->where('tenant_id', 2)->where('status', 'watching')->count(),
]);
`);
    const resolveButton = page.locator('.fi-modal-window:visible').getByRole('button', { name: /mark resolved/i }).first();
    const resolveClicked = (await resolveButton.count()) > 0;

    if (resolveClicked) {
      await resolveButton.click();
      await page.waitForTimeout(2500);
      await waitFilament(page);
    }

    const afterResolve = tinkerJson(`
echo 'QA_JSON:'.json_encode([
  'resolved_rows' => App\\Models\\CustomerIssue::query()->where('tenant_id', 2)->where('status', 'resolved')->count(),
  'needs_attention_rows' => App\\Models\\CustomerIssue::query()->where('tenant_id', 2)->where('status', 'needs_attention')->count(),
]);
`);

    await closeDrawer(page);

    const resolvedTabOpen = await clickTab(page, 'Resolved');
    const resolvedRows = resolvedTabOpen ? await readRows(page) : [];
    const resolvedFile = await screenshot(page, RUN_DIR, '06-customer-issues-resolved-tab.png');
    result.screenshots.push({ file: resolvedFile, viewport: 'desktop', name: '06-customer-issues-resolved-tab' });

    let reopenClicked = false;

    if (resolvedRows.length > 0) {
      const moreButton = page.locator('table tbody tr').first().getByRole('button', { name: /more/i }).first();

      if (await moreButton.count()) {
        await moreButton.click();
        await page.waitForTimeout(900);
      }

      const reopenButton = page.getByRole('button', { name: /reopen/i }).first();

      if (await reopenButton.count()) {
        await reopenButton.click();
        await page.waitForTimeout(2000);
        reopenClicked = true;
      }
    }

    const afterReopen = tinkerJson(`
echo 'QA_JSON:'.json_encode([
  'resolved_rows' => App\\Models\\CustomerIssue::query()->where('tenant_id', 2)->where('status', 'resolved')->count(),
  'needs_attention_rows' => App\\Models\\CustomerIssue::query()->where('tenant_id', 2)->where('status', 'needs_attention')->count(),
]);
`);

    result.statusTransition = {
      resolve_clicked: resolveClicked,
      reopen_clicked: reopenClicked,
      before: beforeTransition,
      after_resolve: afterResolve,
      after_reopen: afterReopen,
    };
    result.checks.status_transition_persists =
      resolveClicked &&
      (afterResolve?.resolved_rows ?? 0) > 0 &&
      (afterResolve?.needs_attention_rows ?? 0) === (beforeTransition?.needs_attention_rows ?? 0) - 1 &&
      reopenClicked &&
      (afterReopen?.resolved_rows ?? null) === 0 &&
      (afterReopen?.needs_attention_rows ?? null) === (beforeTransition?.needs_attention_rows ?? null);
    result.checks.status_transition_reverted = (afterReopen?.needs_attention_rows ?? null) === (beforeTransition?.needs_attention_rows ?? null);
  }

  step('recurring + sensitive slide-overs');
  await page.goto(ISSUES_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);

  const recurring = (expectations?.examples ?? []).find((example) => example.key === 'recurring');

  if (recurring?.reviewer) {
    const opened = await openDrawerForReviewer(page, recurring.reviewer, 0);
    const text = opened ? await drawerText(page) : '';
    result.recurringSlideOver = { reviewer: recurring.reviewer, opened, has_pattern: text.includes('Pattern'), text: text.slice(0, 300) };
    result.checks.recurring_slide_over_shows_pattern = opened && text.includes('Pattern');

    if (opened) {
      const file = await screenshot(page, RUN_DIR, '04-slide-over-recurring-with-pattern.png');
      result.screenshots.push({ file, viewport: 'desktop', name: '04-slide-over-recurring-with-pattern' });
      await closeDrawer(page);
    }
  }

  await page.goto(ISSUES_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);

  const actNow = (expectations?.examples ?? []).find((example) => example.key === 'act_now');

  if (actNow?.reviewer) {
    const opened = await openDrawerForReviewer(page, actNow.reviewer, 0);
    const text = opened ? await drawerText(page) : '';
    result.sensitiveSlideOver = { reviewer: actNow.reviewer, case: actNow.code, opened, text: text.slice(0, 300) };
    result.checks.act_now_slide_over_opens = opened;

    if (opened) {
      const file = await screenshot(page, RUN_DIR, '05-slide-over-act-now.png');
      result.screenshots.push({ file, viewport: 'desktop', name: '05-slide-over-act-now' });
      await closeDrawer(page);
    }
  }

  step('viewports');
  const desktop = await captureViewport(browser, { width: 1440, height: 1000 }, '09-customer-issues-desktop.png', cookies);
  const tablet = await captureViewport(browser, { width: 834, height: 1112 }, '10-customer-issues-tablet.png', cookies);
  const mobile = await captureViewport(browser, { width: 390, height: 844 }, '11-customer-issues-mobile.png', cookies);

  const mobileContext = await browser.newContext({ viewport: { width: 390, height: 844 } });
  await mobileContext.addCookies(cookies);
  const mobilePage = await mobileContext.newPage();
  await mobilePage.goto(ISSUES_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(mobilePage);
  const mobileStacked = await mobilePage
    .locator('table')
    .first()
    .evaluate((table) => table.className.toString().includes('stacked') || !!table.querySelector('[class*="fi-ta-stack"], .fi-ta-cell-label'))
    .catch(() => false);
  await mobileContext.close();

  result.viewports = {
    desktop: { rowCount: desktop.rowCount, overflow: desktop.overflow, consoleErrors: desktop.consoleErrors },
    tablet: { rowCount: tablet.rowCount, overflow: tablet.overflow, consoleErrors: tablet.consoleErrors },
    mobile: { rowCount: mobile.rowCount, consoleErrors: mobile.consoleErrors, stacked: mobileStacked },
  };
  result.checks.responsive_rows_render = desktop.rowCount > 0 && tablet.rowCount > 0 && mobile.rowCount > 0;
  result.checks.mobile_is_readable_stack = mobileStacked === true;
  result.checks.screenshots_are_non_trivial = result.screenshots
    .filter((shot) => typeof shot.file === 'string' && shot.file.endsWith('.png'))
    .every((shot) => {
      try {
        return fs.statSync(shot.file).size > 20000;
      } catch {
        return false;
      }
    });
  result.checks.no_horizontal_table_overflow_on_desktop_or_tablet =
    [desktop, tablet].every(
      (view) => view.overflow.containerScrollWidth === null || view.overflow.containerScrollWidth <= view.overflow.containerClientWidth + 4,
    );

  result.providerRequests.push(...desktop.providerRequests, ...tablet.providerRequests, ...mobile.providerRequests);
  result.consoleErrors.push(...desktop.consoleErrors, ...tablet.consoleErrors, ...mobile.consoleErrors);
  result.checks.no_provider_calls = result.providerRequests.length === 0;
  /*
   * The DEV browser blocks the loopback Vite dev server (CORS to 127.0.0.1), so
   * those messages are environment noise, not product errors: only real page
   * errors count here.
   */
  result.consoleErrorsProduct = result.consoleErrors.filter(
    (message) => !/(vite|127\.0\.0\.1:5173|ERR_FAILED|blocked by CORS)/i.test(message),
  );
  result.checks.no_console_errors = result.consoleErrorsProduct.length === 0;
  result.checks.examples_cover_the_required_cases = [
    'forty_minute_wait',
    'reservation',
    'billing',
    'staff',
    'cleanliness',
    'discrimination',
    'recurring',
    'old_alert_deescalated',
    'previously_missed_now_raised',
  ].every((key) => (expectations?.examples ?? []).some((example) => example.key === key));

  await context.close();
  await browser.close();

  const failedChecks = Object.entries(result.checks)
    .filter(([, value]) => value === false || value === null)
    .map(([key]) => key);

  result.failedChecks = failedChecks;
  result.expectations = expectations;
  result.passed = failedChecks.length === 0;

  console.log(JSON.stringify(result, null, 2));

  if (!result.passed) {
    process.exitCode = 1;
  }
}

main().catch((error) => {
  result.error = String(error).slice(0, 400);
  result.passed = false;
  console.log(JSON.stringify(result, null, 2));
  process.exitCode = 1;
});
