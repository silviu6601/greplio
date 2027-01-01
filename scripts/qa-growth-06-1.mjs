import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const projectRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const outDir = path.resolve(process.argv[2] || '/tmp/growth-06-1-browser');
const tenant = process.argv[3];
const locationId = Number(process.argv[4] || 107);
if (!tenant) throw new Error('A QA tenant UUID is required.');
const shotDir = path.join(outDir, 'screenshots');
fs.mkdirSync(shotDir, { recursive: true });

function envFile(name) {
  const values = {};
  for (const rawLine of fs.readFileSync(path.join(projectRoot, name), 'utf8').split(/\r?\n/)) {
    const line = rawLine.trim();
    const equals = line.indexOf('=');
    if (line && !line.startsWith('#') && equals > 0) {
      values[line.slice(0, equals).trim()] = line.slice(equals + 1).trim().replace(/^["']|["']$/g, '');
    }
  }
  return values;
}

const localEnv = envFile('.env');
const baseUrl = localEnv.APP_URL || 'https://dev.greplio.com';
const browser = await chromium.launch();
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, locale: 'en-US' });
const page = await context.newPage();
const consoleErrors = [];
const pageErrors = [];
const failedRequests = [];
const externalGoogleRequests = [];
const checks = [];
const records = [];

page.on('console', (message) => {
  if (message.type() === 'error') consoleErrors.push({ url: page.url(), text: message.text() });
});
page.on('pageerror', (error) => pageErrors.push({ url: page.url(), text: error.message }));
page.on('requestfailed', (request) => failedRequests.push({
  url: page.url(),
  failed_url: request.url(),
  error: request.failure()?.errorText ?? null,
}));
page.on('request', (request) => {
  if (/bundle\.social|mybusinessaccountmanagement|mybusinessbusinessinformation|businessprofileperformance|googleapis\.com\/v[0-9]+\/accounts/i.test(request.url())) {
    externalGoogleRequests.push({ method: request.method(), url: request.url(), page: page.url() });
  }
});

function check(id, kind, expected, observed, status = 'pass') {
  checks.push({ id, kind, expected, observed, status });
}

async function login() {
  await page.goto(`${baseUrl}/login`, { waitUntil: 'domcontentloaded', timeout: 30_000 });
  await page.locator('input[name="email"]').first().fill('team@greplio.com');
  await page.locator('input[name="password"]').first().fill(localEnv.ADMIN_PASS);
  await Promise.all([
    page.waitForURL(/\/(?:admin|dashboard)/, { timeout: 25_000 }).catch(() => {}),
    page.locator('form').first().locator('button[type="submit"]').first().click(),
  ]);
  await page.waitForLoadState('networkidle').catch(() => {});
}

async function inspectScreen(slug, url) {
  const response = await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 30_000 });
  await page.waitForLoadState('networkidle').catch(() => {});
  await page.waitForTimeout(500);
  const body = (await page.locator('body').innerText()).trim();
  const row = { slug, path: new URL(page.url()).pathname, status: response?.status() ?? 0, viewports: [] };

  for (const width of [1440, 768, 390, 320]) {
    await page.setViewportSize({ width, height: width === 320 ? 568 : 900 });
    await page.waitForTimeout(250);
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1);
    const file = `${slug}-${width}.png`;
    await page.screenshot({ path: path.join(shotDir, file), fullPage: false });
    row.viewports.push({ width, overflow, screenshot: `screenshots/${file}` });
  }
  records.push(row);
  const ok = row.status < 400 && row.viewports.every((viewport) => !viewport.overflow);
  check(`page-load-${slug}`, 'page_load', `${slug} loads at four widths without horizontal overflow`, `HTTP ${row.status}; overflow=${row.viewports.some((v) => v.overflow)}`, ok ? 'pass' : 'fail');

  return body;
}

async function closeDialogs() {
  for (const name of ['Close', 'Cancel']) {
    const button = page.getByRole('button', { name }).last();
    if (await button.isVisible().catch(() => false)) {
      await button.click().catch(() => {});
      await page.waitForTimeout(250);
    }
  }
}

await login();
const locationBase = `/dashboard/${tenant}/locations/${locationId}`;
const screens = [
  ['home', `${baseUrl}${locationBase}/overview`],
  ['posts-calendar', `${baseUrl}${locationBase}/content`],
  ['business-twin', `${baseUrl}${locationBase}/business-twin`],
  ['services', `${baseUrl}${locationBase}/services`],
  ['categories', `${baseUrl}${locationBase}/categories`],
  ['keywords', `${baseUrl}${locationBase}/keywords`],
  ['competitors', `${baseUrl}${locationBase}/competitors`],
  ['opportunities', `${baseUrl}${locationBase}/opportunities`],
  ['admin-ai-tasks', `${baseUrl}/admin/ai-tasks`],
  ['admin-ai-history', `${baseUrl}/admin/ai-history`],
  ['admin-provider-operations', `${baseUrl}/admin/provider-history`],
];
if (!process.env.SKIP_SCREENS) {
  for (const [slug, url] of screens) await inspectScreen(slug, url);
}

// Home notification must link to the exact content record.
await page.setViewportSize({ width: 1440, height: 1000 });
await page.goto(`${baseUrl}${locationBase}/overview`, { waitUntil: 'domcontentloaded' });
await page.waitForLoadState('networkidle').catch(() => {});
await page.getByRole('button', { name: /Notifications/ }).first().click();
const preparedLink = page.locator('a[href*="post="]').filter({ hasText: /prepared post/i }).first();
if (await preparedLink.count()) {
  const href = await preparedLink.getAttribute('href');
  await preparedLink.click();
  await page.waitForLoadState('domcontentloaded');
  check('home-notification-direct-link', 'interaction', 'Home notification opens the exact prepared content record', `Opened ${page.url()}`, /post=\d+/.test(page.url()) ? 'pass' : 'fail');
  check('home-notification-target', 'interaction', 'Notification URL identifies a content record', `Link target ${href}`, /post=\d+/.test(href ?? '') ? 'pass' : 'fail');
} else {
  check('home-notification-direct-link', 'interaction', 'Home notification opens the exact prepared content record', 'No prepared-post notification link found', 'fail');
}

// A record from another location is refused rather than shown under the wrong business.
await page.goto(`${baseUrl}${locationBase}/content?post=278`, { waitUntil: 'domcontentloaded' });
await page.waitForLoadState('networkidle').catch(() => {});
const wrongLocationText = await page.locator('main').innerText();
check('cross-location-content-isolation', 'interaction', 'A content record from another location is not shown under this business', wrongLocationText.includes('Nothing is here yet') && !wrongLocationText.includes('Habitaciones familiares') ? 'Record hidden by location scope' : 'Foreign record visible', wrongLocationText.includes('Nothing is here yet') && !wrongLocationText.includes('Habitaciones familiares') ? 'pass' : 'fail');

// Preview, edit, save, reload and private approval of one isolated dental draft.
await page.goto(`${baseUrl}${locationBase}/content?post=291`, { waitUntil: 'domcontentloaded' });
await page.waitForLoadState('networkidle').catch(() => {});
const openButton = page.getByRole('button', { name: /^Preview$/ }).first();
if (await openButton.count()) {
  await openButton.click();
  await page.waitForTimeout(300);
  const previewText = await page.locator('body').innerText();
  await page.screenshot({ path: path.join(shotDir, 'posts-preview-1440.png') });
  check('post-preview', 'interaction', 'The generated post can be previewed', previewText.includes('Igienizare dentară') ? 'Preview shows the generated text' : 'Preview text missing', previewText.includes('Igienizare dentară') ? 'pass' : 'fail');
  await closeDialogs();
} else {
  check('post-preview', 'interaction', 'The generated post can be previewed', 'Open control not found', 'fail');
}

await page.goto(`${baseUrl}${locationBase}/content?post=291`, { waitUntil: 'domcontentloaded' });
await page.waitForLoadState('networkidle').catch(() => {});
await page.waitForTimeout(1000);
await page.getByRole('button', { name: 'Edit' }).first().click();
await page.waitForTimeout(300);
const bodyField = page.getByLabel('Post text');
const originalBody = await bodyField.inputValue();
const editedBody = `${originalBody} Poți cere informații suplimentare înainte de a alege serviciul.`;
await bodyField.fill(editedBody);
await page.getByRole('button', { name: 'Save changes' }).click();
await page.waitForTimeout(700);
await page.reload({ waitUntil: 'domcontentloaded' });
await page.waitForLoadState('networkidle').catch(() => {});
await page.waitForTimeout(500);
await page.getByRole('button', { name: 'Edit' }).first().click();
await page.waitForTimeout(250);
const reloadedBody = await page.getByLabel('Post text').inputValue();
check('post-edit-save-reload', 'interaction', 'Owner edit persists after reload', reloadedBody.includes('Poți cere informații suplimentare') ? 'Edited text present after reload' : 'Edited text missing after reload', reloadedBody.includes('Poți cere informații suplimentare') ? 'pass' : 'fail');
await closeDialogs();

const approve = page.getByRole('button', { name: 'Approve privately' }).first();
if (await approve.count()) {
  await approve.click();
  await page.waitForTimeout(250);
  await page.getByRole('button', { name: 'Approve privately' }).last().click();
  await page.waitForTimeout(700);
  const afterApproval = await page.locator('body').innerText();
  check('post-private-approval', 'interaction', 'Private approval persists and says nothing was published', /approved|stored safely/i.test(afterApproval) ? 'Approval confirmation shown' : 'Approval confirmation missing', /approved|stored safely/i.test(afterApproval) ? 'pass' : 'fail');
} else {
  check('post-private-approval', 'interaction', 'Private approval persists and says nothing was published', 'Approve privately control not found', 'fail');
}

// Decline one isolated draft.
await page.goto(`${baseUrl}${locationBase}/content?post=292`, { waitUntil: 'domcontentloaded' });
await page.waitForTimeout(500);
const decline = page.getByRole('button', { name: 'Decline' }).first();
await decline.click();
await page.waitForTimeout(300);
await page.getByRole('button', { name: 'Confirm', exact: true }).last().click();
await page.waitForTimeout(600);
await page.reload({ waitUntil: 'domcontentloaded' });
await page.waitForTimeout(400);
const declinedBody = await page.locator('body').innerText();
check('post-decline', 'interaction', 'Owner can decline a generated draft and see its persisted state', declinedBody.includes('Declined') ? 'Persisted Declined state shown' : 'Declined state missing', declinedBody.includes('Declined') ? 'pass' : 'fail');

// Postpone one isolated draft through the action menu.
await page.goto(`${baseUrl}/dashboard/${tenant}/locations/109/content?post=309`, { waitUntil: 'domcontentloaded' });
await page.waitForTimeout(1000);
await page.getByRole('button', { name: 'Postpone' }).first().click();
await page.waitForTimeout(600);
await page.reload({ waitUntil: 'domcontentloaded' });
await page.waitForTimeout(400);
const postponedBody = await page.locator('body').innerText();
check('post-postpone', 'interaction', 'Owner can postpone a generated draft and see its persisted state', postponedBody.includes('Postponed') ? 'Persisted Postponed state shown' : 'Postponed state missing', postponedBody.includes('Postponed') ? 'pass' : 'fail');

// Home and bell must resolve the approved and declined notifications after reload.
await page.goto(`${baseUrl}${locationBase}/overview`, { waitUntil: 'domcontentloaded' });
await page.reload({ waitUntil: 'domcontentloaded' });
await page.waitForTimeout(500);
const homeText = await page.locator('body').innerText();
const resolved = !homeText.includes('Detartraj profesional') || !/post needs/i.test(homeText);
check('notification-resolution', 'interaction', 'Approved and declined content no longer waits for review after reload', resolved ? 'Closed records are absent from waiting items' : 'Closed content still waiting', resolved ? 'pass' : 'fail');
await page.screenshot({ path: path.join(shotDir, 'home-after-review-actions-1440.png') });

const applicationFailed = failedRequests.filter((request) => !/region1\.google-analytics\.com/.test(request.failed_url));
check('console-clean', 'runtime', 'No browser console or page errors', `${consoleErrors.length} console, ${pageErrors.length} page`, consoleErrors.length === 0 && pageErrors.length === 0 ? 'pass' : 'fail');
check('network-clean', 'runtime', 'No failed application requests', `${applicationFailed.length} failed application requests`, applicationFailed.length === 0 ? 'pass' : 'fail');
check('no-google-publication', 'runtime', 'Private review actions make zero external Google publication requests', `${externalGoogleRequests.length} matching requests`, externalGoogleRequests.length === 0 ? 'pass' : 'fail');

const output = {
  generated_at: new Date().toISOString(),
  revision: process.env.TESTED_SHA || null,
  environment: baseUrl,
  operator: 'automated browser',
  business_case: 'GROWTH-06.1 fictional QA tenant',
  tenant,
  location_id: locationId,
  records,
  checks,
  console_errors: consoleErrors,
  page_errors: pageErrors,
  failed_requests: failedRequests,
  external_google_requests: externalGoogleRequests,
  summary: {
    screens: records.length,
    captures: records.reduce((total, record) => total + record.viewports.length, 0),
    passed: checks.filter((row) => row.status === 'pass').length,
    failed: checks.filter((row) => row.status === 'fail').length,
  },
};
fs.writeFileSync(path.join(outDir, 'walkthrough.json'), JSON.stringify(output, null, 2) + '\n');
console.log(`Browser QA: ${output.summary.screens} screens, ${output.summary.captures} captures, ${output.summary.passed} passed, ${output.summary.failed} failed.`);
await browser.close();
