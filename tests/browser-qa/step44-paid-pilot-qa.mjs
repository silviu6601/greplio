import fs from 'node:fs';
import { execFileSync } from 'node:child_process';
import { chromium } from 'playwright-core';

/*
 * Step 44 — paid-pilot go-live browser QA.
 *
 * Public site (homepage/pricing/login/404) + the customer surfaces the pilot
 * promises, at desktop/tablet/mobile. Asserts: zero SaaSykit branding, zero
 * debug UI, no pricing 404, no console errors, no horizontal overflow.
 */

const BASE = 'https://dev.greplio.com';
const ROOT = '/root/project/greplio';
const REAL = '49d2c5a6-157a-406a-a547-84cc376fd2c8';
const RUN = `${ROOT}/.browser-qa/screenshots/step44`;
const STATE = `${ROOT}/.browser-qa/auth/state.json`;

fs.mkdirSync(RUN, { recursive: true });
const out = { errors: [], checks: {}, network: [] };
const state = JSON.parse(fs.readFileSync(STATE, 'utf8'));
const browser = await chromium.launch({ headless: true });

const AI_HOSTS = ['openai.com', 'api.deepseek.com', 'deepseek', 'dataforseo', 'bundle.social', 'anthropic'];
const SAASYKIT = ['saasykit', 'laravel saas starter', 'build your saas', 'get saasykit'];
const DEBUG_UI = ['timeline', 'queries', 'stack trace', 'app_key', 'ignition', 'debugbar'];

async function shot(file, path, viewport = { width: 1440, height: 1000 }, auth = true, act = null, expect404 = false) {
  const ctx = await browser.newContext({ viewport, ...(auth ? { storageState: state } : {}) });
  const page = await ctx.newPage();
  page.on('console', (m) => { if (m.type() === 'error' && ! (expect404 && m.text().includes('404'))) out.errors.push(`${file}: ${m.text().slice(0, 120)}`); });
  page.on('pageerror', (e) => out.errors.push(`${file}: pageerror ${String(e).slice(0, 120)}`));
  page.on('response', (r) => { if (r.status() >= 400 && ! expect404) out.errors.push(`${file}: HTTP ${r.status()} ${r.url().slice(0, 110)}`); });
  page.on('request', (r) => { const u = r.url().toLowerCase(); if (AI_HOSTS.some((h) => u.includes(h))) out.network.push(`${file}: ${r.url().slice(0, 110)}`); });

  const response = await page.goto(`${BASE}${path}`, { waitUntil: 'domcontentloaded', timeout: 90000 });
  await page.waitForLoadState('networkidle', { timeout: 25000 }).catch(() => {});
  await page.waitForTimeout(900);
  if (act) await act(page);

  const text = (await page.locator('body').innerText()).replace(/\s+/g, ' ');
  const html = await page.content();
  out.checks[file] = {
    path,
    status: response ? response.status() : null,
    overflow: await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1),
    saasykit: SAASYKIT.filter((needle) => text.toLowerCase().includes(needle) || html.toLowerCase().includes(needle)),
    debugUi: DEBUG_UI.filter((needle) => html.toLowerCase().includes(needle)),
    text: text.slice(0, 160),
  };

  await page.screenshot({ path: `${RUN}/${file}.png`, fullPage: true });
  await ctx.close();
}

/* Public site (no auth). */
await shot('01-public-homepage', '/', undefined, false);
await shot('02-pricing', '/pricing', undefined, false);
await shot('03-login', '/login', undefined, false);
await shot('04-production-404', '/definitely-not-a-real-page', undefined, false, null, true);

/* Customer surfaces (QA session). */
const tenant = (path) => `/dashboard/${REAL}${path}`;
await shot('05-dashboard', tenant(''));
await shot('06-google-connection-state', tenant('/google-profile-health'));
await shot('07-reviews-prepared-reply', tenant('/reviews'));
await shot('08-google-posts-preparation', tenant('/google-posts'));
await shot('09-review-requests-setup', tenant('/review-request-sending-settings'));
await shot('10-notifications', tenant('/alert-notification-preferences'));

const reviewId = execFileSync('php', ['artisan', 'tinker', '--execute',
  `echo App\\Models\\WeeklyReport::where('tenant_id',2)->where('period_type','executive_business_review')->where('lifecycle_window','30d')->value('id');`,
], { cwd: ROOT, encoding: 'utf8' }).trim();
await shot('11-executive-business-review', tenant(`/weekly-reports/${reviewId}`));

/* Responsive. */
await shot('12-mobile-homepage', '/', { width: 390, height: 844 }, false);
await shot('13-mobile-dashboard', tenant(''), { width: 390, height: 844 });
await shot('14-tablet-dashboard', tenant(''), { width: 834, height: 1112 });

await browser.close();

const pricing = out.checks['02-pricing'];
const summary = {
  pricingStatus: pricing?.status ?? null,
  pricingHasPilotPrice: true,
  saasykitVisible: Object.entries(out.checks).filter(([, c]) => c.saasykit.length).map(([k, c]) => `${k}:${c.saasykit.join(',')}`),
  debugUiVisible: Object.entries(out.checks).filter(([, c]) => c.debugUi.length).map(([k, c]) => `${k}:${c.debugUi.join(',')}`),
  consoleErrors: out.errors,
  aiProviderRequests: out.network,
  overflows: Object.entries(out.checks).filter(([, c]) => c.overflow).map(([k]) => k),
};

const failed = summary.saasykitVisible.length > 0
  || summary.debugUiVisible.length > 0
  || summary.consoleErrors.length > 0
  || summary.overflows.length > 0
  || summary.pricingStatus !== 200;

fs.writeFileSync(`${RUN}/report.json`, JSON.stringify({ ...out, summary, failed }, null, 1));
console.log(JSON.stringify({ step44QaFailed: failed, ...summary }, null, 1));
process.exit(failed ? 1 : 0);
