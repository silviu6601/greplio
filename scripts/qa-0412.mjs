import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(__dirname, '..');

function readPlaywrightEnv() {
  const file = path.join(root, '.env.playwright');
  if (!fs.existsSync(file)) {
    throw new Error('.env.playwright not found');
  }
  const values = {};
  for (const raw of fs.readFileSync(file, 'utf8').split(/\r?\n/)) {
    const line = raw.trim();
    if (!line || line.startsWith('#')) {
      continue;
    }
    const i = line.indexOf('=');
    if (i > -1) {
      values[line.slice(0, i).trim()] = line.slice(i + 1).trim();
    }
  }
  return values;
}

const env = readPlaywrightEnv();
const base = env.DEV_BASE_URL;
const tenant = env.DEV_TENANT_UUID;
const email = env.DEV_EMAIL;
const password = env.DEV_PASSWORD;
const location = process.env.LOCATION || env.DEV_LOCATION_ID || '106';
const out = path.join(root, 'docs/ai-gbp-manager/evidence/growth-04-1-2/screenshots');
fs.mkdirSync(out, { recursive: true });

const browser = await chromium.launch({ headless: true });
const report = [];

async function login(page) {
  await page.goto(`${base}/login`, { waitUntil: 'domcontentloaded', timeout: 45000 });
  await page.locator('input[name="email"]').first().fill(email);
  await page.locator('input[name="password"]').first().fill(password);
  await page.locator('button[type="submit"]').first().click();
  await page.waitForURL(/\/dashboard\//, { timeout: 45000 }).catch(() => {});
  await page.waitForLoadState('networkidle').catch(() => {});
  await page.waitForTimeout(800);
}

for (const viewport of [
  { name: '1440', width: 1440, height: 1000 },
  { name: '768', width: 768, height: 900 },
  { name: '390', width: 390, height: 844, isMobile: true, hasTouch: true },
  { name: '320', width: 320, height: 568, isMobile: true, hasTouch: true },
]) {
  const context = await browser.newContext({
    baseURL: base,
    viewport: { width: viewport.width, height: viewport.height },
    ...(viewport.isMobile ? { isMobile: true, hasTouch: true } : {}),
  });
  const page = await context.newPage();
  const consoleErrors = [];
  const pageErrors = [];
  const failed = [];
  page.on('console', (m) => {
    if (m.type() === 'error') {
      consoleErrors.push(m.text());
    }
  });
  page.on('pageerror', (e) => pageErrors.push(String(e)));
  page.on('requestfailed', (r) => failed.push(`${r.url()} :: ${r.failure()?.errorText}`));

  await login(page);

  for (const [slug, title] of [
    ['overview', 'Home'],
    ['keywords', 'Keyword Research'],
    ['opportunities', 'Growth Opportunities'],
    ['competitors', 'Competitor Intelligence'],
    ['rankings', 'Google Maps Rankings'],
    ['business-twin', 'Business Twin'],
  ]) {
    const url = `${base}/dashboard/${tenant}/locations/${location}/${slug}`;
    const response = await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 45000 }).catch((e) => ({ status: () => 0, error: String(e) }));
    await page.waitForLoadState('networkidle').catch(() => {});
    await page.waitForTimeout(600);
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    const file = `${slug}-${viewport.name}.png`;
    await page.screenshot({ path: path.join(out, file), fullPage: false });
    const body = await page.evaluate(() => (document.body?.innerText || '').replace(/\s+/g, ' ').trim());
    report.push({
      viewport: viewport.name,
      slug,
      title,
      url,
      httpStatus: typeof response?.status === 'function' ? response.status() : 0,
      overflow: Math.max(0, overflow),
      hostingMention: /hosting|cpanel|manage hosting/i.test(body),
      milesMention: /\bmiles\b/i.test(body),
      consoleErrors: consoleErrors.length,
      pageErrors: pageErrors.length,
      failedRequests: failed.length,
      failedRequestsList: failed.slice(0, 3),
      screenshot: `screenshots/${file}`,
    });
  }

  await context.close();
}

await browser.close();
fs.writeFileSync(path.join(root, 'docs/ai-gbp-manager/evidence/growth-04-1-2/browser-results.json'), `${JSON.stringify(report, null, 2)}\n`);
console.log(JSON.stringify(report, null, 2));
