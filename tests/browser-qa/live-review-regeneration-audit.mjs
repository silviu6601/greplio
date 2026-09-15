/*
 * Step 25C.0 — live review-reply regeneration audit.
 *
 * Opens the real Reviews experience as the QA user and verifies that what the
 * browser shows is what the database holds for the regenerated suggested
 * replies, captures screenshots for the live archive, and proves that rendering
 * the pages makes no provider call.
 *
 * Usage:
 *   node tests/browser-qa/live-review-regeneration-audit.mjs \
 *     --tenant=<tenant uuid> --after=<path to after/all-reviews-after.json> --out=<dir>
 */
import { chromium } from 'playwright';
import fs from 'node:fs';
import path from 'node:path';
import { PROJECT_ROOT, AUTH_STATE_PATH, ensureDirs } from './common.mjs';

const BASE = 'https://dev.greplio.com';

const args = process.argv.slice(2);
const arg = (name, fallback = '') => {
  const match = args.find((a) => a.startsWith(`--${name}=`));

  return match ? match.split('=').slice(1).join('=') : fallback;
};

const TENANT = arg('tenant');
const AFTER = arg('after');
const OUT = arg('out', path.join(PROJECT_ROOT, '.browser-qa/tmp/live-step25c0'));

if (!TENANT || !AFTER) {
  console.error('--tenant and --after are required');
  process.exit(2);
}

ensureDirs();
fs.mkdirSync(OUT, { recursive: true, mode: 0o700 });

const snapshot = JSON.parse(fs.readFileSync(AFTER, 'utf8'));
const reviews = (snapshot.reviews || []).filter((r) => (r.draft?.draft_text || '').trim() !== '');
const normalize = (value) => (value || '').replace(/\s+/g, ' ').trim();

// One representative review per case we care about, chosen from the real corpus.
const pick = (predicate) => reviews.find(predicate);
const sample = [
  ['rating-only-positive', pick((r) => !normalize(r.review_text) && (r.rating || 0) >= 4)],
  ['detailed-positive', pick((r) => (r.rating || 0) >= 4 && normalize(r.review_text).length > 200)],
  ['mixed', pick((r) => (r.rating || 0) === 3 || (r.analysis?.sentiment === 'mixed' && (r.rating || 0) <= 4))],
  ['negative', pick((r) => (r.rating || 0) <= 2 && normalize(r.review_text).length > 40)],
  ['sensitive', pick((r) => ['high', 'critical'].includes(r.risk?.risk_level) && normalize(r.review_text).length > 40)],
  ['third-party', pick((r) => /his wife|her husband|my friend|my son|my daughter|they were|went there with/i.test(normalize(r.review_text)))],
  ['romanian', pick((r) => (r.original_language || '').toLowerCase().startsWith('ro') && normalize(r.review_text).length > 25)],
  ['spanish', pick((r) => (r.original_language || '').toLowerCase().startsWith('es'))],
].filter(([, review]) => review);

const state = JSON.parse(fs.readFileSync(AUTH_STATE_PATH, 'utf8'));
const browser = await chromium.launch({ headless: true });
const context = await browser.newContext({ viewport: { width: 1600, height: 1100 } });
await context.addCookies(state.cookies || []);
const page = await context.newPage();

const providerRequests = [];
const consoleErrors = [];
page.on('request', (request) => {
  if (/deepseek|api\.openai\.com|api\.bundle\.social/i.test(request.url())) {
    providerRequests.push(request.url());
  }
});
page.on('pageerror', (error) => consoleErrors.push(String(error).slice(0, 200)));

const report = {
  tenant: TENANT,
  captured_at_utc: new Date().toISOString(),
  screenshots: [],
  checks: [],
  providerRequests,
  consoleErrors,
  matches: 0,
  mismatches: [],
};

async function shot(name) {
  const file = path.join(OUT, name);
  await page.screenshot({ path: file, fullPage: false });
  report.screenshots.push({ file, name });

  return file;
}

// 1. Reviews table (top of the live list).
await page.goto(`${BASE}/dashboard/${TENANT}/reviews`, { waitUntil: 'domcontentloaded' });
await page.waitForLoadState('networkidle', { timeout: 45000 }).catch(() => {});
await page.waitForTimeout(1500);
const tableBody = await page.locator('body').innerText();
report.checks.push({ check: 'reviews_table_renders', pass: tableBody.includes('Suggested Reply') });
report.checks.push({ check: 'reviews_table_has_rows', pass: (await page.locator('table tbody tr').count()) > 5 });
const tableRowCount = await page.locator('table tbody tr').count();
report.tableRows = tableRowCount;
await shot('01-reviews-table-top.png');
await page.screenshot({ path: path.join(OUT, '02-reviews-table-full.png'), fullPage: true });
report.screenshots.push({ file: path.join(OUT, '02-reviews-table-full.png'), name: '02-reviews-table-full.png' });

// 2. Per-review detail pages: the suggested reply shown must equal the DB reply.
let index = 0;
for (const [label, review] of sample) {
  const expected = normalize(review.draft.draft_text);
  const engineer = normalize(review.draft.metadata?.review_reply_intelligence?.engine || '');
  const url = `${BASE}/dashboard/${TENANT}/reviews/${review.review_id}`;
  await page.goto(url, { waitUntil: 'domcontentloaded' });
  await page.waitForLoadState('networkidle', { timeout: 45000 }).catch(() => {});
  await page.waitForTimeout(900);
  const body = normalize(await page.locator('body').innerText());
  const shown = body.includes(expected);
  report.checks.push({
    check: `review_${review.review_id}_${label}_shows_db_reply`,
    pass: shown,
    engine: engineer,
    language: review.original_language,
    rating: review.rating,
  });

  if (shown) {
    report.matches++;
  } else {
    report.mismatches.push({ review_id: review.review_id, label, expected: expected.slice(0, 160) });
  }

  index++;
  await page.screenshot({ path: path.join(OUT, `1${index}-review-${label}.png`), fullPage: true });
  report.screenshots.push({ file: path.join(OUT, `1${index}-review-${label}.png`), name: `1${index}-review-${label}.png` });
}

// 3. Back to the table for the closing screenshot.
await page.goto(`${BASE}/dashboard/${TENANT}/reviews`, { waitUntil: 'domcontentloaded' });
await page.waitForLoadState('networkidle', { timeout: 45000 }).catch(() => {});
await page.waitForTimeout(1200);
await shot('20-reviews-table-final.png');

report.checks.push({ check: 'no_provider_request_during_render', pass: providerRequests.length === 0 });
report.pass = report.checks.every((check) => check.pass);

fs.writeFileSync(path.join(OUT, 'ui-verification.json'), JSON.stringify(report, null, 2));
await browser.close();

console.log(JSON.stringify({
  pass: report.pass,
  tableRows: report.tableRows,
  samples: sample.length,
  matches: report.matches,
  mismatches: report.mismatches,
  providerRequests: providerRequests.length,
  screenshots: report.screenshots.length,
  out: OUT,
}, null, 2));

process.exit(report.pass ? 0 : 1);
