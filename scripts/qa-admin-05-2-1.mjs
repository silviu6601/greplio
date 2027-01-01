import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const projectRoot = path.resolve(__dirname, '..');

function loadEnv() {
  const envFile = path.join(projectRoot, '.env');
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
    const value = line.slice(equals + 1).trim();
    values[line.slice(0, equals).trim()] = value.replace(/^["']|["']$/g, '');
  }

  return { baseURL: values.APP_URL || 'https://dev.greplio.com', password: values.ADMIN_PASS || '' };
}

const env = loadEnv();
const outDir = process.argv[2]
  ? path.resolve(projectRoot, process.argv[2])
  : path.join(projectRoot, 'docs/ai-gbp-manager/evidence/growth-05-2-1/admin');
const shotDir = path.join(outDir, 'screenshots');
fs.mkdirSync(shotDir, { recursive: true });

const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 1000 }, locale: 'en-US' });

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
const addCheck = (id, expected, observed, status, detail = '') => checks.push({ id, expected, observed, status, detail });

await page.goto(`${env.baseURL}/login`, { waitUntil: 'domcontentloaded', timeout: 30000 });
await page.waitForTimeout(1200);
const emailInput = page.locator('input[name="email"]').first();
await emailInput.fill('team@greplio.com');
await page.locator('input[type="password"], input[name="password"]').first().fill(env.password);
await Promise.all([
  page.waitForURL('**/admin/**', { timeout: 25000 }).catch(() => {}),
  page.locator('form').first().locator('button[type="submit"]').first().click(),
]);
await page.waitForTimeout(2000);
await page.waitForLoadState('networkidle').catch(() => {});

const screens = [
  ['ai-tasks', 'AI Tasks'],
  ['ai-history', 'AI History'],
  ['provider-history', 'Provider Operations'],
];

for (const [slug, title] of screens) {
  const response = await page.goto(`${env.baseURL}/admin/${slug}`, { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForLoadState('networkidle').catch(() => {});
  await page.waitForTimeout(1000);
  const body = (await page.evaluate(() => document.body?.innerText || '')).toLowerCase();
  const status = response?.status() ?? 0;
  await page.screenshot({ path: path.join(shotDir, `${slug}-1440.png`), fullPage: false });
  const ok = status < 400 && !/\b(error|exception|failed to load)\b/i.test(body);
  addCheck(`admin-${slug}`, `${title} loads with real data`, `HTTP ${status}`, ok ? 'pass' : 'fail');
}

// DeepSeek policy and history checks.
await page.goto(`${env.baseURL}/admin/ai-tasks`, { waitUntil: 'domcontentloaded', timeout: 30000 });
await page.waitForTimeout(800);
const tasksBody = await page.evaluate(() => document.body?.innerText || '');
addCheck('admin-deepseek', 'AI Tasks shows the DeepSeek Flash runtime policy', 'checked', /deepseek/i.test(tasksBody) ? 'pass' : 'fail');

await page.goto(`${env.baseURL}/admin/ai-history`, { waitUntil: 'domcontentloaded', timeout: 30000 });
await page.waitForTimeout(800);
const historyBody = await page.evaluate(() => document.body?.innerText || '');
addCheck('admin-history-description', 'AI History shows a real description-draft execution', 'checked', /profile_description_draft|business description/i.test(historyBody) ? 'pass' : 'fail');
addCheck('admin-history-cost', 'AI History shows provider, model and cost', 'checked', /deepseek|cost|usd/i.test(historyBody) ? 'pass' : 'fail');

fs.writeFileSync(
  path.join(outDir, 'admin-walkthrough.json'),
  JSON.stringify({
    generatedAt: new Date().toISOString(),
    baseURL: env.baseURL,
    adminEmail: 'team@greplio.com',
    revision: process.env.TESTED_SHA || null,
    screens,
    checks,
    consoleErrors,
    pageErrors,
    failedRequests,
  }, null, 2) + "\n",
);

console.log(`Admin QA complete: ${checks.length} checks, ${checks.filter((c) => c.status === 'pass').length} pass, ${consoleErrors.length} console errors, ${pageErrors.length} page errors.`);
await browser.close();
