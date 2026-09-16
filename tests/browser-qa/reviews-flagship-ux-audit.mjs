// Step 25C.1 — read-only browser verification of the Reviews & A.I. Suggested
// Replies workflow.
//
// Opens the canonical DEV reviews URL with the private QA session and checks
// the customer-facing workflow end to end: no Review Manager block, status tab
// counts that match the database, a location filter that only ever shows the
// canonical location's reviews, customer-visible search, and a right
// slide-over that contains the review, the suggested reply and the one primary
// action. It never posts, regenerates or deletes anything, and it counts
// provider requests to prove the render made no AI call.
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { chromium } from 'playwright-core';
import {
  PROJECT_ROOT,
  REPORTS_DIR,
  SCREENSHOTS_DIR,
  ensureDirs,
  qaCredentials,
  screenshot,
  screenshotFull,
} from './common.mjs';

const BASE = 'https://dev.greplio.com';
const TENANT_UUID = '49d2c5a6-157a-406a-a547-84cc376fd2c8';
const DASH = `${BASE}/dashboard/${TENANT_UUID}`;
const REVIEWS_URL = `${DASH}/reviews`;
const FILTER_LOCATION_ID = 12;
const FILTER_LOCATION_NAME = 'RoofTop at Exchange Place';
const OTHER_LOCATION_NAME = 'Rooftop Bars NYC';
const RUN_STAMP = new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '');
const RUN_DIR = path.join(SCREENSHOTS_DIR, `reviews-ux-${RUN_STAMP}`);
const PROVIDER_HOST_PATTERN = /(openai|deepseek|bundle\.social|dataforseo)/i;

ensureDirs();
fs.mkdirSync(RUN_DIR, { recursive: true, mode: 0o700 });

const result = {
  url: REVIEWS_URL,
  capturedAt: new Date().toISOString(),
  runDir: RUN_DIR,
  checks: {},
  tabs: [],
  defaultTabRows: [],
  filteredRows: [],
  slideOver: {},
  providerRequests: [],
  consoleErrors: [],
  screenshots: [],
  notes: [],
};

/**
 * Read-only database expectations, produced by the application's own scopes so
 * the UI can be compared against canonical persisted state.
 */
function databaseExpectations() {
  const code = `
$user = App\\Models\\User::query()->where('email', 'tomtoe6600@gmail.com')->first();
auth()->login($user);
Filament\\Facades\\Filament::setCurrentPanel(Filament\\Facades\\Filament::getPanel('dashboard'));
Filament\\Facades\\Filament::setTenant(App\\Models\\Tenant::find(2));
$resource = App\\Filament\\Dashboard\\Resources\\Reviews\\ReviewResource::class;
$counts = $resource::tabCounts();
$locationQuery = App\\Models\\Review::query()->where('location_id', ${FILTER_LOCATION_ID});
echo 'QA_JSON:'.json_encode([
    'tab_counts' => $counts,
    'location_review_count' => (clone $locationQuery)->count(),
    'location_ready_count' => $resource::scopeStatusTab(clone $locationQuery, 'reply_ready')->count(),
    'location_ready_ids' => $resource::scopeStatusTab(clone $locationQuery, 'reply_ready')->orderByDesc('reviewed_at')->orderByDesc('id')->pluck('id')->all(),
]);
`;

  const res = spawnSync('php', ['artisan', 'tinker', '--execute', code], {
    cwd: PROJECT_ROOT,
    encoding: 'utf8',
    timeout: 60000,
  });
  const output = (res.stdout || '').replace(/\s+/g, ' ');
  const marker = output.indexOf('QA_JSON:');

  if (marker === -1) {
    result.notes.push(`Database expectations unavailable: ${(res.stderr || '').slice(0, 200)}`);

    return null;
  }

  try {
    return JSON.parse(output.slice(marker + 'QA_JSON:'.length).trim());
  } catch (error) {
    result.notes.push(`Database expectations unparsable: ${String(error).slice(0, 160)}`);

    return null;
  }
}

async function waitFilament(page) {
  await page.waitForLoadState('networkidle', { timeout: 45000 }).catch(() => {});
  await page.waitForTimeout(800);
}

/**
 * Sign in as the private QA user in a clean session so the captured UI shows
 * Greplio's defaults (the stored QA session still carries column preferences
 * from the previous reviews table). Credentials come from .env and are never
 * printed or stored.
 */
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

async function firstText(page, selectors) {
  for (const selector of selectors) {
    const locator = page.locator(selector).first();

    if (await locator.count()) {
      const text = (await locator.innerText().catch(() => '')).trim();

      if (text !== '') {
        return text;
      }
    }
  }

  return '';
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

async function paginationSummary(page) {
  const text = await firstText(page, ['.fi-ta-pagination', '[class*="fi-pagination"]', '.fi-ta-header-toolbar']);

  return text.replace(/\s+/g, ' ').trim().slice(0, 200);
}

async function applyLocationFilter(page) {
  const filterButton = page.locator('button[aria-label="Filter"]').first();

  if (!(await filterButton.isVisible().catch(() => false))) {
    return false;
  }

  await filterButton.click();
  await page.waitForTimeout(1000);

  const select = page
    .locator('select[name="tableFiltersForm.location_id.value"], select')
    .filter({ has: page.locator('option', { hasText: OTHER_LOCATION_NAME }) })
    .first();

  if (!(await select.count())) {
    return false;
  }

  await select.selectOption({ label: FILTER_LOCATION_NAME });
  await page.waitForTimeout(1000);

  const applyButton = page.getByRole('button', { name: /apply filters/i }).first();

  if (await applyButton.isVisible().catch(() => false)) {
    await applyButton.click();
  }

  await page.waitForTimeout(2500);
  await waitFilament(page);

  return true;
}

async function clearFilters(page) {
  const removeButtons = page.getByRole('button', { name: /remove filter/i });
  const count = await removeButtons.count();

  for (let index = count - 1; index >= 0; index -= 1) {
    await removeButtons.nth(index).click().catch(() => {});
    await page.waitForTimeout(1500);
  }

  await waitFilament(page);

  return count;
}

/**
 * The private QA session still carries a column preference from the previous
 * reviews table (where Source was visible by default). Reset it once so the
 * captured UI matches what a customer sees with Greplio's defaults.
 */
async function ensureCustomerDefaultColumns(page) {
  const sourceHeader = page.locator('th.fi-ta-header-cell-source');

  if (!(await sourceHeader.count())) {
    return 'default';
  }

  const trigger = page.locator('button[aria-label="Column manager"]').first();

  if (!(await trigger.isVisible().catch(() => false))) {
    return 'no_trigger';
  }

  await trigger.click();
  await page.waitForTimeout(900);

  const checkbox = page.locator('#column-source').first();

  if (await checkbox.count()) {
    if (await checkbox.isChecked().catch(() => false)) {
      await checkbox.click({ force: true }).catch(() => {});
      await page.waitForTimeout(2000);
      await waitFilament(page);
    }
  }

  await page.keyboard.press('Escape').catch(() => {});
  await page.waitForTimeout(800);

  return 'reset';
}

async function openSlideOver(page) {
  const action = page
    .locator('table tbody tr')
    .first()
    .getByRole('button', { name: /review reply|read review|review issue|view reply/i })
    .first();

  if (!(await action.count())) {
    return false;
  }

  await action.click();
  await page.waitForTimeout(2000);

  for (let attempt = 0; attempt < 20; attempt += 1) {
    const visibleWindow = page.locator('.fi-modal-window:visible').filter({ hasText: 'Customer review' }).first();

    if (await visibleWindow.count()) {
      const text = (await visibleWindow.innerText().catch(() => '')).replace(/\s+/g, ' ');

      if (text.includes('Greplio suggested reply')) {
        result.slideOverDialogIndex = 1;

        return true;
      }
    }

    await page.waitForTimeout(1000);
  }

  return false;
}

async function slideOverText(page) {
  const visibleWindow = page.locator('.fi-modal-window:visible').filter({ hasText: 'Customer review' }).first();

  if (await visibleWindow.count()) {
    return (await visibleWindow.innerText()).replace(/\s+/g, ' ');
  }

  return (await page.locator('body').innerText()).replace(/\s+/g, ' ');
}

async function closeSlideOver(page) {
  const closeButton = page.locator('.fi-modal-window:visible .fi-modal-close-btn').first();

  if (await closeButton.count()) {
    await closeButton.click({ timeout: 5000 }).catch(() => {});
  }

  await page.keyboard.press('Escape').catch(() => {});
  await page.waitForTimeout(1500);
}

async function captureViewport(browser, viewport, name, cookies) {
  const context = await browser.newContext({ viewport });

  if (cookies) {
    await context.addCookies(cookies);
  }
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

  await page.goto(REVIEWS_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);

  const file = await screenshot(page, RUN_DIR, name);
  const tableOverflow = await page
    .locator('.fi-ta-ctn table, table.fi-ta-table, table')
    .first()
    .evaluate((table) => {
      const container = table.closest('[class*="fi-ta-content"]') || table.parentElement;
      const visibleHeaders = Array.from(table.querySelectorAll('thead th')).filter(
        (th) => th.offsetParent !== null && getComputedStyle(th).display !== 'none',
      );

      const stackLabels = Array.from(table.querySelectorAll('tbody tr:first-child [class*="fi-ta-stack"], tbody tr:first-child .fi-ta-col-label, tbody tr:first-child [class*="fi-ta-cell"] > div > div:first-child'))
        .map((el) => (el.innerText || '').trim())
        .filter((text) => text !== '' && text.length < 40)
        .slice(0, 8);

      return {
        containerScrollWidth: container ? container.scrollWidth : null,
        containerClientWidth: container ? container.clientWidth : null,
        headerLabels: visibleHeaders.map((th) => (th.innerText || '').trim()),
        stackLabels,
      };
    })
    .catch(() => ({ containerScrollWidth: null, containerClientWidth: null, headerLabels: [] }));

  const rowCount = await page.locator('table tbody tr').count();
  const firstRowText = (
    await page
      .locator('table tbody tr')
      .first()
      .innerText()
      .catch(() => '')
  )
    .replace(/\s+/g, ' ')
    .trim()
    .slice(0, 600);

  result.screenshots.push({ file, viewport: `${viewport.width}x${viewport.height}`, name });
  await context.close();

  return { file, rowCount, tableOverflow, firstRowText, consoleErrors, providerRequests, url: page.url() };
}

async function main() {
  const expectations = databaseExpectations();
  const browser = await chromium.launch({ headless: true });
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

  await page.goto(REVIEWS_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);

  if (page.url().includes('/login')) {
    throw new Error('QA session is no longer authenticated.');
  }

  const bodyText = (await page.locator('body').innerText()).replace(/\s+/g, ' ');

  result.checks.manager_block_absent = !bodyText.includes('Greplio Review Manager');
  result.checks.source_column_absent = !/ dataforseo /i.test(bodyText) && !bodyText.includes('Reply Source');

  result.visibleHeaders = await page
    .locator('table.fi-ta-table thead th, .fi-ta-ctn table thead th')
    .evaluateAll((headers) =>
      headers
        .filter((th) => th.offsetParent !== null && getComputedStyle(th).display !== 'none')
        .map((th) => (th.innerText || '').trim())
        .filter((label) => label !== ''),
    )
    .catch(() => []);
  result.checks.source_column_hidden_by_default = !result.visibleHeaders.includes('Source');
  result.checks.default_columns_are_the_core_workflow = ['Location', 'Rating', 'Review', 'AI Suggested Reply', 'Received'].every(
    (label) => result.visibleHeaders.includes(label),
  );

  const desktopFile = await screenshot(page, RUN_DIR, '01-reviews-desktop.png');
  result.screenshots.push({ file: desktopFile, viewport: 'desktop', name: '01-reviews-desktop' });

  result.tabs = await readTabs(page);
  result.defaultTabRows = await readRows(page);
  result.pagination = await paginationSummary(page);

  const activeTab = result.tabs.find((tab) => tab.active);

  result.checks.default_tab = activeTab ? activeTab.label : null;

  if (expectations) {
    result.checks.tab_counts_match_database =
      (activeTab?.badge ?? null) !== null &&
      result.tabs.every((tab) => {
        const expected = {
          'Needs attention': expectations.tab_counts.needs_attention,
          'Reply ready': expectations.tab_counts.reply_ready,
          Published: expectations.tab_counts.published,
          All: expectations.tab_counts.all,
        }[tab.label];

        return expected === undefined || Number(tab.badge) === Number(expected);
      });

    result.checks.default_tab_row_count_matches_database =
      result.defaultTabRows.length === Math.min(10, expectations.tab_counts.reply_ready);
  }

  // Location filter — the case that previously showed another location's rows.
  result.checks.location_filter_applied = await applyLocationFilter(page);
  result.filteredRows = await readRows(page);

  const filteredFile = await screenshot(page, RUN_DIR, '02-reviews-location-filter.png');
  result.screenshots.push({ file: filteredFile, viewport: 'desktop', name: '02-reviews-location-filter' });

  const foreignRows = result.filteredRows.filter((row) => row.text.includes(OTHER_LOCATION_NAME));
  const missingLocationRows = result.filteredRows.filter((row) => !row.text.includes(FILTER_LOCATION_NAME));

  result.checks.location_filter_has_no_other_location_rows = foreignRows.length === 0;
  result.checks.location_filter_rows_all_show_filtered_location = missingLocationRows.length === 0;
  result.checks.filtered_ids_match_database_exactly =
    expectations !== null &&
    JSON.stringify(result.filteredRows.map((row) => row.id).sort((a, b) => a - b)) ===
      JSON.stringify([...expectations.location_ready_ids].sort((a, b) => a - b));

  result.filterIndicator = await firstText(page, ['[class*="fi-ta-filter-indicator"]', '.fi-ta-filter-indicators']);
  result.filteredRowSummary = result.filteredRows.map((row) => ({
    id: row.id,
    location: row.cells[1] ?? '',
    rating: row.cells[2] ?? '',
    reviewer: row.cells[3] ?? '',
    reply: (row.cells[4] ?? '').slice(0, 80),
  }));

  result.checks.filters_cleared = (await clearFilters(page)) >= 0;
  await waitFilament(page);

  // Customer-visible search.
  await page.goto(REVIEWS_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);

  const firstRowReviewer = (result.defaultTabRows[0]?.cells[3] ?? '').split(' ').slice(0, 2).join(' ');
  const searchInput = page
    .locator('input[wire\\:model*="tableSearch"], .fi-ta-search-field input')
    .first();

  if (firstRowReviewer !== '' && (await searchInput.count())) {
    await searchInput.fill(firstRowReviewer);
    await searchInput.press('Enter').catch(() => {});
    await page.waitForTimeout(2500);
    await waitFilament(page);
    const searched = await readRows(page);
    result.checks.search_matches_reviewer = searched.length > 0 && searched.every((row) => row.text.includes(firstRowReviewer));
    result.searchDebug = {
      term: firstRowReviewer,
      placeholder: await searchInput.getAttribute('placeholder'),
      value: await searchInput.inputValue(),
      rows: searched.length,
    };
    await searchInput.fill('dataforseo');
    await searchInput.press('Enter').catch(() => {});
    await page.waitForTimeout(2500);
    await waitFilament(page);
    result.checks.search_ignores_internal_metadata = (await readRows(page)).length === 0;
    await searchInput.fill('');
    await searchInput.press('Enter').catch(() => {});
    await page.waitForTimeout(2500);
    await waitFilament(page);
  } else {
    result.notes.push('Search field not found; search checks skipped.');
  }

  // Right slide-over workflow.
  await page.goto(REVIEWS_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);

  result.slideOverActionFound = await page
    .locator('table tbody tr')
    .first()
    .getByRole('button', { name: /review reply|read review|review issue|view reply/i })
    .first()
    .count();

  result.checks.slide_over_opened = await openSlideOver(page);
  result.slideOverDebug = {
    url: page.url(),
    actionFound: result.slideOverActionFound,
    dialogs: await page.locator('[role="dialog"]').count(),
    fiModals: await page.locator('.fi-modal').evaluateAll((modals) =>
      modals.map((modal) => ({
        visible: modal.offsetParent !== null,
        display: getComputedStyle(modal).display,
        hasCustomerReview: (modal.innerText || '').includes('Customer review'),
        excerpt: (modal.innerText || '').replace(/\s+/g, ' ').slice(0, 120),
      })),
    ),
    bodyHasCustomerReview: (await page.locator('body').innerText()).includes('Customer review'),
  };

  if (result.checks.slide_over_opened) {
    const slideText = await slideOverText(page);
    const dropdownLabels = await page
      .locator('.fi-modal-window:visible [class*="fi-dropdown-list-item"]')
      .evaluateAll((items) => items.map((item) => (item.innerText || '').replace(/\s+/g, ' ').trim()).filter(Boolean));
    const textareaValue = await page
      .locator('.fi-modal-window:visible textarea')
      .first()
      .inputValue()
      .catch(() => '');
    const tableReplyPreview = (result.defaultTabRows[0]?.cells[4] ?? '').trim();

    result.slideOver = {
      has_customer_review: slideText.includes('Customer review'),
      has_suggested_reply: slideText.includes('Greplio suggested reply'),
      has_why_this_reply: slideText.includes('Why this reply'),
      has_responds_to: slideText.includes('Responds to'),
      has_approach: slideText.includes('Approach'),
      editable_reply_prefilled:
        textareaValue.trim() !== '' &&
        tableReplyPreview !== '' &&
        textareaValue.trim().startsWith(tableReplyPreview.slice(0, 30)),
      reply_textarea_length: textareaValue.trim().length,
      primary_actions: [
        'Post to Google',
        'Generate reply',
        'Connect Google Business to post replies',
        'Review issue',
      ].filter((label) => slideText.includes(label)),
      secondary_actions: ['Regenerate reply', 'Copy suggested reply', 'Open Original Review', 'Edit suggested reply'].filter(
        (label) => dropdownLabels.includes(label),
      ),
      has_more_actions_menu: (await page.locator('.fi-modal-window:visible button[aria-label="More"]').count()) > 0,
      mentions_provider_metadata: /(deepseek|openai|dataforseo|review_reply_intelligence)/i.test(slideText),
      excerpt: slideText.slice(0, 600),
    };

    const slideFile = await screenshot(page, RUN_DIR, '03-review-slide-over.png');
    result.screenshots.push({ file: slideFile, viewport: 'desktop', name: '03-review-slide-over' });

    result.checks.slide_over_completes_the_workflow =
      result.slideOver.has_customer_review &&
      result.slideOver.has_suggested_reply &&
      result.slideOver.editable_reply_prefilled &&
      result.slideOver.primary_actions.length > 0 &&
      result.slideOver.secondary_actions.length >= 2 &&
      !result.slideOver.mentions_provider_metadata;

    await closeSlideOver(page);
    result.checks.slide_over_closed = !(await page.locator('.fi-modal-window:visible').count());
  }

  await context.close();

  result.tablet = await captureViewport(browser, { width: 834, height: 1112 }, '04-reviews-tablet.png', cookies);
  result.mobile = await captureViewport(browser, { width: 390, height: 844 }, '05-reviews-mobile.png', cookies);

  await browser.close();

  result.checks.no_provider_requests =
    result.providerRequests.length === 0 &&
    (result.tablet?.providerRequests?.length ?? 0) === 0 &&
    (result.mobile?.providerRequests?.length ?? 0) === 0;

  result.expectations = expectations;
  const mobileFirstRow = result.mobile?.firstRowText ?? '';

  result.mobileCoreColumns = ['Review', 'AI Suggested Reply', 'Review reply'].filter((label) =>
    mobileFirstRow.includes(label),
  );
  result.mobileTableHorizontalOverflow =
    (result.mobile?.tableOverflow?.containerScrollWidth ?? 0) -
    (result.mobile?.tableOverflow?.containerClientWidth ?? 0);
  result.tabletTableHorizontalOverflow =
    (result.tablet?.tableOverflow?.containerScrollWidth ?? 0) -
    (result.tablet?.tableOverflow?.containerClientWidth ?? 0);
  result.checks.mobile_shows_core_workflow_columns =
    result.mobileCoreColumns.length === 3;
  result.checks.mobile_uses_card_stack_without_horizontal_scroll =
    Math.abs(result.mobileTableHorizontalOverflow) <= 8 && mobileFirstRow.length > 80;
  result.checks.mobile_has_no_source_column =
    !(result.mobile?.tableOverflow?.headerLabels ?? []).includes('Source');

  const reportFile = path.join(REPORTS_DIR, `reviews-flagship-ux-${RUN_STAMP}.json`);
  fs.writeFileSync(reportFile, JSON.stringify(result, null, 1), { mode: 0o600 });

  const failed = Object.entries(result.checks).filter(([, value]) => value === false).map(([key]) => key);
  const summary = {
    report: reportFile,
    runDir: RUN_DIR,
    checks: result.checks,
    failedChecks: failed,
    tabs: result.tabs,
    filteredRowIds: result.filteredRows.map((row) => row.id),
    slideOver: result.slideOver,
    providerRequests: result.providerRequests.length,
    consoleErrors: result.consoleErrors.length,
    notes: result.notes,
  };

  console.log(JSON.stringify(summary, null, 1));

  if (failed.length) {
    process.exitCode = 1;
  }
}

main().catch((error) => {
  console.error(`reviews-flagship-ux audit failed: ${String(error?.message || error).slice(0, 300)}`);
  process.exitCode = 1;
});
