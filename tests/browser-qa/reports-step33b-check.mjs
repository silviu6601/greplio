// Step 33B — live DEV verification of the KISS executive Reports UX.
//
// Read-only: no report email is sent, no report action is submitted, no
// production report row is created. Captures the required screenshots and
// checks text clipping, horizontal overflow and internal terminology.
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright-core';
import { AUTH_STATE_PATH, SCREENSHOTS_DIR, ensureDirs, screenshot, screenshotFull } from './common.mjs';

const BASE = 'https://dev.greplio.com';
const TENANT = '49d2c5a6-157a-406a-a547-84cc376fd2c8';
const DASH = `${BASE}/dashboard/${TENANT}`;
const REPORTS_URL = `${DASH}/reports`;
const ARCHIVE_URL = `${DASH}/weekly-reports`;
const RUN_STAMP = new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '');
const RUN_DIR = path.join(SCREENSHOTS_DIR, `reports-step33b-${RUN_STAMP}`);
const PROVIDER_HOST_PATTERN = /(openai|deepseek|bundle\.social|dataforseo|twilio\.com|slack\.com)/i;
const INTERNAL_TERMS = [
  'HQ intelligence', 'risk score', 'fingerprint', 'evidence refs', 'evidence_refs',
  'provider', 'deepseek', 'openai', 'model:', 'action code', 'fact type',
  'DataForSEO', 'raw payload', 'prompt version', 'playbook',
];

ensureDirs();
fs.mkdirSync(RUN_DIR, { recursive: true, mode: 0o700 });

const result = {
  runDir: RUN_DIR,
  checks: {},
  sections: {},
  screenshots: [],
  consoleErrors: [],
  providerRequests: [],
  networkIssues: [],
  firstViewport: {},
  detail: {},
};

const checks = result.checks;
const failed = [];

function record(name, passed, detail = null) {
  checks[name] = passed;
  if (!passed) failed.push(detail ? `${name}: ${detail}` : name);
}

async function visibleText(page) {
  return (await page.locator('body').innerText()).replace(/\s+/g, ' ');
}

async function overflow(page) {
  return page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 2);
}

async function clipped(page) {
  return page.evaluate(() => {
    const nodes = Array.from(document.querySelectorAll('h1,h2,h3,p,span,li,td,th,a,button'));
    let clipped = 0;
    for (const node of nodes) {
      const style = getComputedStyle(node);
      if (style.display === 'none' || style.visibility === 'hidden' || node.offsetParent === null) continue;
      if (style.textOverflow === 'ellipsis' || style.overflow === 'hidden') continue;
      if (node.scrollWidth > node.clientWidth + 4 && (node.innerText || '').trim() !== '' && style.whiteSpace !== 'nowrap') clipped++;
    }
    return clipped;
  });
}

function attach(page) {
  page.on('console', (msg) => {
    if (msg.type() === 'error') result.consoleErrors.push(msg.text().slice(0, 200));
  });
  page.on('request', (req) => {
    if (PROVIDER_HOST_PATTERN.test(req.url())) result.providerRequests.push(`${req.method()} ${req.url().slice(0, 140)}`);
  });
  page.on('response', (res) => {
    if (res.status() >= 500 && res.url().startsWith(BASE)) result.networkIssues.push(`${res.status()} ${res.url().slice(0, 120)}`);
  });
}

async function goTo(page, url) {
  await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.waitForLoadState('networkidle', { timeout: 30000 }).catch(() => {});
  await page.waitForTimeout(1200);
}

async function scrollToHeading(page, label) {
  await page.getByText(label, { exact: false }).first().scrollIntoViewIfNeeded({ timeout: 8000 }).catch(() => {});
  await page.waitForTimeout(600);
}

const browser = await chromium.launch({ headless: true });

try {
  const context = await browser.newContext({ storageState: AUTH_STATE_PATH, viewport: { width: 1440, height: 1000 } });
  const page = await context.newPage();
  attach(page);

  /* 1. Reports initial viewport */
  await goTo(page, REPORTS_URL);
  const firstText = await visibleText(page);
  result.screenshots.push(await screenshot(page, RUN_DIR, '01-reports-initial-viewport.png'));

  result.firstViewport = {
    hasThisPeriod: /New reviews/i.test(firstText),
    hasAttention: firstText.includes('Needs your attention'),
    hasWhatChanged: firstText.includes('What changed'),
    hasGreplioHandled: firstText.includes('Greplio handled'),
  };

  record('first_viewport_answers_value', result.firstViewport.hasThisPeriod && result.firstViewport.hasAttention);
  record('first_viewport_has_work_sections', result.firstViewport.hasWhatChanged && result.firstViewport.hasGreplioHandled);
  record('first_viewport_no_internal_terms', !INTERNAL_TERMS.some((t) => firstText.toLowerCase().includes(t.toLowerCase())), INTERNAL_TERMS.join(', '));
  record('desktop_no_overflow', !(await overflow(page)));
  record('desktop_no_clipping', (await clipped(page)) === 0);

  /* 2. Needs your attention area */
  await scrollToHeading(page, 'Needs your attention');
  result.screenshots.push(await screenshot(page, RUN_DIR, '02-needs-your-attention.png'));

  /* 3. What changed + Greplio handled */
  await scrollToHeading(page, 'What changed');
  result.screenshots.push(await screenshot(page, RUN_DIR, '03-what-changed-and-greplio-handled.png'));

  /* 4. Locations + What happens next */
  await scrollToHeading(page, 'Locations');
  result.screenshots.push(await screenshot(page, RUN_DIR, '04-locations-and-next.png'));

  /* 5. Previous reports */
  await scrollToHeading(page, 'Previous reports');
  const previousText = await visibleText(page);
  result.screenshots.push(await screenshot(page, RUN_DIR, '05-previous-reports.png'));
  record('history_is_compact', /Previous reports/.test(previousText) && /View all reports/.test(previousText));
  record('delivery_is_compact', /Report delivery/.test(previousText) && /Manage/.test(previousText));

  /* 6. View all reports / archive */
  await goTo(page, ARCHIVE_URL);
  const archiveText = await visibleText(page);
  result.screenshots.push(await screenshot(page, RUN_DIR, '06-view-all-reports-archive.png'));
  record('archive_lists_canonical_reports', /Canonical/.test(archiveText) && /Period/.test(archiveText) && /Delivered/.test(archiveText));
  record('archive_no_internal_terms', !INTERNAL_TERMS.some((t) => archiveText.toLowerCase().includes(t.toLowerCase())));

  /* 7-8. Weekly report detail */
  const weeklyHref = await page.locator('table tbody tr a[href*="/weekly-reports/"]').first().getAttribute('href').catch(() => null);

  if (weeklyHref) {
    await goTo(page, weeklyHref.startsWith('http') ? weeklyHref : `${BASE}${weeklyHref}`);
    const weeklyText = await visibleText(page);
    result.screenshots.push(await screenshot(page, RUN_DIR, '07-weekly-detail-top.png'));
    await scrollToHeading(page, 'Observed outcomes');
    result.screenshots.push(await screenshot(page, RUN_DIR, '08-weekly-detail-lower.png'));

    result.detail.weekly = {
      hasSummary: weeklyText.includes('Executive summary'),
      hasAttention: weeklyText.includes('Needs your attention'),
      hasChanged: weeklyText.includes('What changed'),
      hasHandled: weeklyText.includes('What Greplio did'),
      hasOutcomes: weeklyText.includes('Observed outcomes'),
      hasNext: weeklyText.includes('What happens next'),
      hasMeasurementDetails: weeklyText.includes('Measurement details'),
      legacyTerms: ['Risky Reviews', 'Open Risk Alerts', 'Location Ranking'].filter((t) => weeklyText.includes(t)),
    };

    record('weekly_detail_contract', result.detail.weekly.hasSummary && result.detail.weekly.hasAttention && result.detail.weekly.hasChanged && result.detail.weekly.hasHandled && result.detail.weekly.hasNext);
    record('weekly_detail_no_legacy_terms', result.detail.weekly.legacyTerms.length === 0, (result.detail.weekly.legacyTerms || []).join(', '));
    record('weekly_detail_has_measurement_details', result.detail.weekly.hasMeasurementDetails);
    record('weekly_detail_no_internal_terms', !INTERNAL_TERMS.some((t) => weeklyText.toLowerCase().includes(t.toLowerCase())));
  } else {
    record('weekly_detail_contract', false, 'no weekly report link found');
  }

  /* 9. Monthly report (from the main page control) */
  await goTo(page, REPORTS_URL);
  await page.locator('#reports-period-type').selectOption('monthly').catch(() => {});
  await page.waitForTimeout(2500);
  const monthlyText = await visibleText(page);
  result.screenshots.push(await screenshot(page, RUN_DIR, '09-monthly-period.png'));
  record('monthly_period_renders', /New reviews/i.test(monthlyText) && (await overflow(page)) === false);

  /* 10. One-location report */
  const optionValue = await page.locator('#reports-scope option').nth(1).getAttribute('value').catch(() => null);
  if (optionValue) {
    await page.locator('#reports-scope').selectOption(optionValue).catch(() => {});
    await page.waitForTimeout(2500);
  }
  const singleText = await visibleText(page);
  result.screenshots.push(await screenshot(page, RUN_DIR, '10-one-location.png'));
  record('single_location_renders', /New reviews/i.test(singleText) && !(await overflow(page)));
  record('single_location_no_ai_terms', !INTERNAL_TERMS.some((t) => singleText.toLowerCase().includes(t.toLowerCase())));

  /* 11. Tablet */
  const tablet = await browser.newContext({ storageState: AUTH_STATE_PATH, viewport: { width: 834, height: 1112 } });
  const tabletPage = await tablet.newPage();
  await goTo(tabletPage, REPORTS_URL);
  result.screenshots.push(await screenshotFull(tabletPage, RUN_DIR, '11-tablet.png'));
  record('tablet_no_overflow', !(await overflow(tabletPage)));
  record('tablet_no_clipping', (await clipped(tabletPage)) === 0);

  /* 12. Mobile */
  const mobile = await browser.newContext({ storageState: AUTH_STATE_PATH, viewport: { width: 390, height: 844 } });
  const mobilePage = await mobile.newPage();
  await goTo(mobilePage, REPORTS_URL);
  result.screenshots.push(await screenshotFull(mobilePage, RUN_DIR, '12-mobile.png'));
  record('mobile_no_overflow', !(await overflow(mobilePage)));
  record('mobile_no_clipping', (await clipped(mobilePage)) === 0);

  record('no_provider_calls_on_render', result.providerRequests.length === 0, result.providerRequests.join(' | '));
  record('no_console_errors', result.consoleErrors.length === 0, result.consoleErrors.join(' | '));
  record('no_server_errors', result.networkIssues.length === 0, result.networkIssues.join(' | '));
} finally {
  await browser.close();
}

result.failedChecks = failed;
result.passed = failed.length === 0;
result.checksPassed = Object.values(checks).filter(Boolean).length;
result.checksTotal = Object.keys(checks).length;

console.log(JSON.stringify(result, null, 1));

if (failed.length > 0) process.exitCode = 1;
