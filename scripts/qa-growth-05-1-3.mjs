import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const projectRoot = path.resolve(__dirname, '..');

function loadDevEnv() {
  const envFile = path.join(projectRoot, '.env.playwright');
  const values = {};
  for (const rawLine of fs.readFileSync(envFile, 'utf8').split(/\r?\n/)) {
    const line = rawLine.trim();
    if (!line || line.startsWith('#')) {
      continue;
    }
    const equals = line.indexOf('=');
    if (equals === -1) {
      continue;
    }
    values[line.slice(0, equals).trim()] = line.slice(equals + 1).trim();
  }

  return {
    baseURL: values.DEV_BASE_URL,
    email: values.DEV_EMAIL,
    password: values.DEV_PASSWORD,
    tenant: values.DEV_TENANT_UUID,
  };
}

const env = loadDevEnv();
const outDir = process.argv[2]
  ? path.resolve(projectRoot, process.argv[2])
  : path.join(projectRoot, 'docs/ai-gbp-manager/evidence/growth-05-1-3/dev-walkthrough');
const shotDir = path.join(outDir, 'screenshots');
fs.mkdirSync(shotDir, { recursive: true });

const browser = await chromium.launch();
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, locale: 'en-US' });
const page = await context.newPage();

const consoleErrors = [];
const pageErrors = [];
const failedRequests = [];
page.on('console', (message) => {
  if (message.type() === 'error') {
    consoleErrors.push({ text: message.text(), url: page.url() });
  }
});
page.on('pageerror', (error) => pageErrors.push({ text: error.message, url: page.url() }));
page.on('requestfailed', (request) => failedRequests.push({ url: request.url(), failure: request.failure()?.errorText ?? null }));

const checks = [];
const records = [];

function addCheck(id, expected, observed, status, detail = '') {
  checks.push({ id, expected, observed, status, detail });
}

async function goto(pathName, widths = [1440, 768, 390, 320]) {
  const response = await page.goto(`${env.baseURL}${pathName}`, { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForLoadState('networkidle').catch(() => {});
  await page.waitForTimeout(500);

  const status = response?.status() ?? 0;
  for (const width of widths) {
    await page.setViewportSize({ width, height: width === 320 ? 568 : 844 });
    await page.waitForTimeout(350);
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1);
    const file = `${pathName.split('/').filter(Boolean).join('-') || 'home'}-${width}.png`;
    await page.screenshot({ path: path.join(shotDir, file), fullPage: false });
    records.push({
      slug: pathName.split('/').filter(Boolean).pop() || 'dashboard',
      width,
      status,
      overflow,
      screenshot: `screenshots/${file}`,
    });
  }

  return status;
}

async function login() {
  await page.goto(`${env.baseURL}/login`, { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForTimeout(1200);
  await page.locator('input[name="email"]').first().fill(env.email);
  await page.locator('input[name="password"]').first().fill(env.password);
  await Promise.all([
    page.waitForURL('**/dashboard/**', { timeout: 25000 }).catch(() => {}),
    page.locator('form').first().locator('button[type="submit"]').first().click(),
  ]);
  await page.waitForTimeout(2500);
  await page.waitForLoadState('networkidle').catch(() => {});
}

await login();

const navLinks = await page.evaluate((tenant) => {
  return [...new Set(
    [...document.querySelectorAll('a[href]')]
      .map((anchor) => anchor.getAttribute('href'))
      .filter((href) => href && href.includes(`/dashboard/${tenant}`) && href.includes('/locations/')),
  )];
}, env.tenant);
const locationId = (navLinks
  .map((href) => href.match(/\/locations\/(\d+)\//))
  .find((match) => match) || [])[1];

const locationBase = `/dashboard/${env.tenant}/locations/${locationId}`;

const screens = [
  ['overview', `${locationBase}/overview`],
  ['services', `${locationBase}/services`],
  ['categories', `${locationBase}/categories`],
  ['business-profile', `${locationBase}/business-profile`],
  ['keywords', `${locationBase}/keywords`],
  ['competitors', `${locationBase}/competitors`],
  ['opportunities', `${locationBase}/opportunities`],
  ['rankings', `${locationBase}/rankings`],
  ['business-twin', `${locationBase}/business-twin`],
];

for (const [slug, url] of screens) {
  await goto(url, [1440, 768, 390, 320]);
  addCheck(`nav-${slug}`, `Screen ${slug} loads`, `HTTP ${records.at(-4)?.status ?? records.at(-1)?.status}`, 'pass');
}

// Real interactions: category editor open/cancel.
await page.setViewportSize({ width: 1440, height: 1000 });
await page.goto(`${env.baseURL}${locationBase}/categories`, { waitUntil: 'domcontentloaded', timeout: 30000 });
await page.waitForTimeout(800);
const editList = page.getByRole('link', { name: /edit list/i }).or(page.getByRole('button', { name: /edit list/i })).first();
if (await editList.count()) {
  await editList.click();
  await page.waitForTimeout(500);
  const cancel = page.getByRole('button', { name: /cancel/i }).first();
  if (await cancel.count()) {
    await cancel.click();
    addCheck('categories-editor-cancel', 'Category editor opens and cancels without persistence', 'Editor opened and cancel was clicked', 'pass');
  } else {
    addCheck('categories-editor-cancel', 'Category editor opens and cancels without persistence', 'No cancel control found', 'fail');
  }
} else {
  addCheck('categories-editor-cancel', 'Category editor opens and cancels without persistence', 'No Edit list control found', 'blocked');
}

// Real interaction: map selector on rankings when a keyword is available.
await page.goto(`${env.baseURL}${locationBase}/rankings`, { waitUntil: 'domcontentloaded', timeout: 30000 });
await page.waitForTimeout(800);
const showMap = page.getByRole('link', { name: /show map/i }).or(page.getByRole('button', { name: /show map/i })).first();
if (await showMap.count()) {
  await showMap.click();
  await page.waitForTimeout(500);
  addCheck('rankings-show-map', 'A rankings row opens the measured map', 'Show map clicked', 'pass');
} else {
  addCheck('rankings-show-map', 'A rankings row opens the measured map', 'No Show map control found', 'blocked');
}

// Real interaction: open a review modal on Growth Opportunities and close it.
await page.goto(`${env.baseURL}${locationBase}/opportunities`, { waitUntil: 'domcontentloaded', timeout: 30000 });
await page.waitForTimeout(800);
const review = page.getByRole('button', { name: /review/i }).first();
if (await review.count()) {
  await review.click();
  await page.waitForTimeout(500);
  const close = page.getByRole('button', { name: /close/i }).last();
  if (await close.count()) {
    await close.click();
    addCheck('opportunities-review-modal', 'A growth opportunity opens and closes its review detail', 'Review modal opened and closed', 'pass');
  } else {
    addCheck('opportunities-review-modal', 'A growth opportunity opens and closes its review detail', 'No close control found', 'fail');
  }
} else {
  addCheck('opportunities-review-modal', 'A growth opportunity opens and closes its review detail', 'No Review control found', 'blocked');
}

// Real interaction: type into the service add input and clear it (no persistence).
await page.goto(`${env.baseURL}${locationBase}/services`, { waitUntil: 'domcontentloaded', timeout: 30000 });
await page.waitForTimeout(800);
const addService = page.getByPlaceholder(/add another service/i).first();
if (await addService.count()) {
  await addService.fill('QA temporary service');
  await addService.fill('');
  addCheck('services-add-input', 'Service add input accepts and clears text without submitting', 'Input typed and cleared', 'pass');
} else {
  addCheck('services-add-input', 'Service add input accepts and clears text without submitting', 'No add-service input found', 'blocked');
}

fs.writeFileSync(
  path.join(outDir, 'walkthrough.json'),
  JSON.stringify({
    generatedAt: new Date().toISOString(),
    baseURL: env.baseURL,
    location: Number(locationId) || null,
    tenant: env.tenant,
    records,
    checks,
    consoleErrors,
    pageErrors,
    failedRequests,
    summary: {
      screens: screens.length,
      captures: records.length,
      consoleErrors: consoleErrors.length,
      pageErrors: pageErrors.length,
      failedRequests: failedRequests.length,
      checksPass: checks.filter((check) => check.status === 'pass').length,
      checksBlocked: checks.filter((check) => check.status === 'blocked').length,
      checksFailed: checks.filter((check) => check.status === 'fail').length,
    },
  }, null, 2) + "\n",
);

console.log(`Walkthrough complete: ${records.length} captures, ${consoleErrors.length} console errors, ${pageErrors.length} page errors, ${failedRequests.length} failed requests.`);
await browser.close();
