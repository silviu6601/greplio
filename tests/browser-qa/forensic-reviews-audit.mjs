// Step 25A.2 — read-only UI verification of the target tenant's Reviews page.
//
// Opens the canonical reviews URL with the stored QA session, records what the
// UI actually shows (tab counts, table rows, pagination, suggested-reply
// preview, detail/slide-over behaviour) and writes JSON + screenshots for the
// forensic archive. It never approves, publishes, or changes anything.
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright-core';
import { AUTH_STATE_PATH, ensureDirs, PROJECT_ROOT, screenshotFull } from './common.mjs';

const BASE = 'https://dev.greplio.com';
const TENANT_UUID = '49d2c5a6-157a-406a-a547-84cc376fd2c8';
const REVIEWS_URL = `${BASE}/dashboard/${TENANT_UUID}/reviews`;
const OUT_DIR = path.join(PROJECT_ROOT, 'storage/app/greplio/review/private/forensic-step25a2');
const RUN_DIR = path.join(OUT_DIR, 'ui-screenshots');

ensureDirs();
fs.mkdirSync(OUT_DIR, { recursive: true, mode: 0o755 });
fs.mkdirSync(RUN_DIR, { recursive: true, mode: 0o755 });

const result = {
  url: REVIEWS_URL,
  capturedAt: new Date().toISOString(),
  title: null,
  heading: null,
  tabs: [],
  filters: [],
  tableRowsOnFirstPage: null,
  pagination: null,
  pagesWalked: 0,
  totalRowsAcrossPages: 0,
  suggestedReplyPreviews: 0,
  reviewActionVisible: null,
  detailOpened: false,
  detailFields: {},
  consoleErrors: [],
  notes: [],
  screenshots: [],
};

const browser = await chromium.launch({ headless: true });
const context = await browser.newContext({
  storageState: AUTH_STATE_PATH,
  viewport: { width: 1500, height: 1100 },
});
const page = await context.newPage();

page.on('console', (message) => {
  if (message.type() === 'error') {
    result.consoleErrors.push(message.text().slice(0, 300));
  }
});

const snap = async (name) => {
  const file = await screenshotFull(page, RUN_DIR, `step25a2-${name}.png`);
  result.screenshots.push(file);
};

const text = async (selector) => {
  try {
    const value = await page.locator(selector).first().innerText({ timeout: 4000 });

    return value.trim();
  } catch {
    return null;
  }
};

try {
  await page.goto(REVIEWS_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.waitForTimeout(4000);

  result.title = await page.title();
  result.heading = await text('h1');
  result.tabs = (await page.locator('.fi-tabs-item, [role="tab"]').allInnerTexts()).map((t) => t.trim()).filter(Boolean);
  result.filters = (await page.locator('.fi-ta-filters, .fi-filters-form, .fi-dropdown-trigger').allInnerTexts())
    .map((t) => t.trim())
    .filter(Boolean)
    .slice(0, 20);

  await snap('01-reviews-list');

  const rowSelector = 'table tbody tr';
  const rowsOnFirstPage = await page.locator(rowSelector).count();
  result.tableRowsOnFirstPage = rowsOnFirstPage;
  result.suggestedReplyPreviews = await page.locator('table tbody tr td:has-text("Suggested")').count();

  const bodyText = await text('body');

  if (bodyText) {
    const paginationMatch = bodyText.match(/(Showing|Rezultate|din)\s+[\d\s.,–-]+/i);
    result.pagination = paginationMatch ? paginationMatch[0].replace(/\s+/g, ' ').trim() : null;
  }

  const rowLocator = page.locator(rowSelector);
  const totalRowPattern = await page.locator('table tbody tr').count();
  let walked = 0;

  while (walked < 25) {
    const next = page.locator('button[aria-label*="Next"], a[aria-label*="Next"], button:has-text("Next")').first();

    if (await next.count() === 0 || await next.isDisabled().catch(() => true)) {
      break;
    }

    await next.click();
    await page.waitForTimeout(1800);
    walked++;
    result.totalRowsAcrossPages += await rowLocator.count();
  }

  result.pagesWalked = walked;
  result.totalRowsAcrossPages += totalRowPattern;

  // Detail / slide-over behaviour: open the first row's view action if present.
  const viewAction = page.locator('table tbody tr a[href*="/reviews/"], table tbody tr button:has-text("View")').first();

  if (await viewAction.count() > 0) {
    result.reviewActionVisible = true;
    await viewAction.click();
    await page.waitForTimeout(2500);
    result.detailOpened = true;
    result.detailFields = {
      slideOver: await text('.fi-modal, [role="dialog"]'),
      suggestedReplyVisible: (await page.locator('text=/Suggested reply/i').count()) > 0,
      approveActionVisible: (await page.locator('button:has-text("Approve"), a:has-text("Approve")').count()) > 0,
      rejectActionVisible: (await page.locator('button:has-text("Reject"), a:has-text("Reject")').count()) > 0,
      editActionVisible: (await page.locator('button:has-text("Edit"), a:has-text("Edit")').count()) > 0,
    };
    await snap('02-review-detail');
  } else {
    result.reviewActionVisible = false;
    result.notes.push('No per-row view action found on the reviews list for this tenant.');
  }
} catch (error) {
  result.notes.push(`ERROR: ${error.message}`);
} finally {
  fs.writeFileSync(path.join(OUT_DIR, 'ui-verification.json'), `${JSON.stringify(result, null, 2)}\n`);
  await browser.close();
}

console.log(JSON.stringify({
  ui_total_rows_first_page: result.tableRowsOnFirstPage,
  ui_total_rows_all_pages: result.totalRowsAcrossPages,
  tabs: result.tabs,
  pagination: result.pagination,
  detailOpened: result.detailOpened,
  notes: result.notes,
  output: path.join(OUT_DIR, 'ui-verification.json'),
}, null, 2));
