import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

const root = process.cwd();
const env = {};
for (const rawLine of fs.readFileSync(path.join(root, '.env.playwright'), 'utf8').split(/\r?\n/)) {
  const line = rawLine.trim();
  if (!line || line.startsWith('#')) {
    continue;
  }
  const i = line.indexOf('=');
  if (i > 0) {
    env[line.slice(0, i).trim()] = line.slice(i + 1).trim();
  }
}

const base = env.DEV_BASE_URL.replace(/\/$/, '');
const tenant = env.DEV_TENANT_UUID;
const location = '106';
const outRoot = path.join(root, 'docs/ai-gbp-manager/evidence/growth-04-3-1/dev-walkthrough');
const shotDir = path.join(outRoot, 'screenshots');
fs.mkdirSync(shotDir, { recursive: true });

const browser = await chromium.launch();
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, locale: 'en-US' });
const page = await context.newPage();

const consoleErrors = [];
const pageErrors = [];
const failedRequests = [];
page.on('console', (msg) => {
  if (msg.type() === 'error') {
    consoleErrors.push(msg.text());
  }
});
page.on('pageerror', (err) => pageErrors.push(String(err)));
page.on('requestfailed', (req) => failedRequests.push(`${req.method()} ${req.url()} ${req.failure()?.errorText || ''}`));

const text = () => page.evaluate(() => (document.body?.innerText || '').replace(/\s+/g, ' ').trim());

async function capture(id, title, viewports = [1440, 768, 390, 320]) {
  const body = await text();
  const shots = {};
  const overflow = {};
  for (const width of viewports) {
    await page.setViewportSize({ width, height: width === 320 ? 568 : 844 });
    await page.waitForTimeout(400);
    const file = `${id}-${width}.png`;
    await page.screenshot({ path: path.join(shotDir, file), fullPage: false });
    shots[String(width)] = `screenshots/${file}`;
    overflow[String(width)] = await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1);
  }
  await page.setViewportSize({ width: 1440, height: 1000 });
  return { id, title, url: page.url(), bodyText: body.slice(0, 2400), screenshots: shots, horizontalOverflow: overflow };
}

async function goto(pathname) {
  const res = await page.goto(`${base}${pathname}`, { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForLoadState('networkidle').catch(() => {});
  await page.waitForTimeout(900);
  return res?.status() ?? 0;
}

// Sign in through the real login.
await goto('/login');
await page.waitForTimeout(1200);
await page.locator('input[name="email"]').first().fill(env.DEV_EMAIL);
await page.locator('input[name="password"]').first().fill(env.DEV_PASSWORD);
await Promise.all([
  page.waitForURL('**/dashboard**', { timeout: 25000 }).catch(() => {}),
  page.locator('form').first().locator('button[type="submit"]').first().click(),
]);
await page.waitForTimeout(2000);

const screens = [];
const checks = [];
const add = (name, pass, detail) => checks.push({ name, pass: Boolean(pass), detail });

const home = await goto(`/dashboard/${tenant}/locations/${location}/overview`);
add('home-http', home < 400, `HTTP ${home}`);
screens.push(await capture('home', 'Home'));
const homeBody = screens.at(-1).bodyText;
add('home-research-truth', /Business information ready|Google Maps measurements are available|Local competitors discovered/.test(homeBody), homeBody.slice(0, 400));

await goto(`/dashboard/${tenant}/locations/${location}/keywords`);
screens.push(await capture('keywords', 'Keyword Research'));
add('keywords-market', /Research market|Ia[iș]i|Romania/i.test(screens.at(-1).bodyText), screens.at(-1).bodyText.slice(0, 300));

await goto(`/dashboard/${tenant}/locations/${location}/rankings`);
screens.push(await capture('rankings', 'Google Maps Rankings'));
const rankBody = screens.at(-1).bodyText;
add('rankings-coverage', /Measurement coverage|Top three|Top ten|points/i.test(rankBody), rankBody.slice(0, 400));

await goto(`/dashboard/${tenant}/locations/${location}/competitors`);
screens.push(await capture('competitors', 'Competitor Intelligence'));
const compBody = screens.at(-1).bodyText;
add('competitor-ratings', /Rating|Reviews|4\.[0-9]|\b[0-9]+ reviews\b/.test(compBody), compBody.slice(0, 500));

// Exact opportunity navigation: click the first persisted gap link, then check the target id.
await goto(`/dashboard/${tenant}/locations/${location}/competitors`);
const gapLink = page.locator('a[href*="opportunities"][href*="opportunity="]').first();
const exactNav = (await gapLink.count()) > 0;
if (exactNav) {
  await gapLink.click();
  await page.waitForLoadState('networkidle').catch(() => {});
  await page.waitForTimeout(1200);
  const oppBody = await text();
  add('opportunity-exact', /Opportunity #|The recommendation you asked about/i.test(oppBody), oppBody.slice(0, 300));
  screens.push(await capture('opportunity-detail', 'Growth Opportunity detail', [1440, 390]));
} else {
  add('opportunity-exact', false, 'No persisted competitor gap link was rendered on this DEV business.');
}

await goto(`/dashboard/${tenant}/locations/${location}/opportunities`);
screens.push(await capture('opportunities', 'Growth Opportunities'));

await browser.close();

const report = {
  generatedAt: new Date().toISOString(),
  base,
  tenant,
  location,
  screens,
  checks,
  consoleErrors,
  pageErrors,
  failedRequests,
  passed: checks.filter((c) => c.pass).length,
  failed: checks.filter((c) => !c.pass).length,
};
fs.writeFileSync(path.join(outRoot, 'walkthrough.json'), `${JSON.stringify(report, null, 2)}\n`);
console.log(JSON.stringify({
  screens: screens.length,
  passed: report.passed,
  failed: report.failed,
  consoleErrors: consoleErrors.length,
  pageErrors: pageErrors.length,
  failedRequests: failedRequests.length,
  out: path.join(outRoot, 'walkthrough.json'),
}, null, 2));
for (const c of checks) {
  console.log(`${c.pass ? 'PASS' : 'FAIL'} ${c.name}`);
}
