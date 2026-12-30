// Signed-in DEV check for BUSINESS-TWIN-03.3: one open-opportunity state on every screen. Read only.
import { chromium } from 'playwright';
import fs from 'node:fs';

const env = Object.fromEntries(fs.readFileSync('.env.playwright', 'utf8').split('\n')
    .filter((line) => /^[A-Z_0-9]+=/.test(line)).map((line) => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1).replace(/^["']|["']$/g, '')]));
const out = process.env.OUT ?? 'docs/ai-gbp-manager/evidence/business-twin-03-3';
fs.mkdirSync(`${out}/screens`, { recursive: true });
const root = env.DEV_BASE_URL.replace(/\/$/, '');
const problems = [];
const results = {};
const browser = await chromium.launch();
const page = await (await browser.newContext({ viewport: { width: 1440, height: 900 }, timezoneId: 'Europe/Bucharest' })).newPage();
page.on('console', (m) => m.type() === 'error' && problems.push(`console: ${m.text()}`));
page.on('pageerror', (e) => problems.push(`page: ${e.message}`));
page.on('response', (r) => r.status() >= 400 && problems.push(`${r.status()} ${new URL(r.url()).pathname}`));

const text = async () => (await page.locator('main').innerText()).replace(/\n{2,}/g, '\n');
const capture = async (name) => {
    for (const width of [1440, 768, 390, 320]) {
        await page.setViewportSize({ width, height: 900 });
        await page.reload({ waitUntil: 'networkidle' });
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        if (overflow > 1) problems.push(`sideways scroll ${overflow}px on ${name} at ${width}`);
        await page.screenshot({ path: `${out}/screens/${name}-${width}.png`, fullPage: true });
    }
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.reload({ waitUntil: 'networkidle' });
    results[name] = { url: new URL(page.url()).pathname, text: await text() };
};

await page.goto(`${root}/login`);
await page.fill('input[type=email]', env.DEV_EMAIL);
await page.fill('input[type=password]', env.DEV_PASSWORD);
await Promise.all([page.waitForURL((u) => !u.pathname.endsWith('/login')), page.click('button[type=submit]')]);
await page.goto(`${root}/dashboard`, { waitUntil: 'networkidle' });
await capture('dashboard');
await page.goto(`${root}/dashboard/${env.DEV_TENANT_UUID}/locations/${process.env.LOCATION ?? '106'}/overview`, { waitUntil: 'networkidle' });
await capture('home');
// Real sidebar clicks, as the owner navigates.
for (const [name, label] of [['opportunities', 'Growth Opportunities'], ['businesses', 'Businesses & Locations'], ['reviews', 'Reviews'], ['services', 'Services']]) {
    await page.locator('.fi-sidebar').getByRole('link', { name: label }).first().click();
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(1000);
    await capture(name);
}
// Negative case: another workspace's location.
const before = problems.length;
results.other_workspace_status = (await page.goto(`${root}/dashboard/${env.DEV_TENANT_UUID}/locations/75/overview`)).status();
results.customer_admin_status = (await page.goto(`${root}/admin/ai-tasks`)).status();
problems.splice(before);
results.problems = problems;
fs.writeFileSync(`${out}/customer-results.json`, JSON.stringify(results, null, 2));
console.log(JSON.stringify(results, null, 1));
await browser.close();
