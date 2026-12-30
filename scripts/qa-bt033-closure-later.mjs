// Signed-in DEV check: "Later" on one item changes Home, Growth Opportunities and Businesses & Locations together.
import { chromium } from 'playwright';
import fs from 'node:fs';

const env = Object.fromEntries(fs.readFileSync('.env.playwright', 'utf8').split('\n')
    .filter((line) => /^[A-Z_0-9]+=/.test(line)).map((line) => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1).replace(/^["']|["']$/g, '')]));
const out = 'docs/ai-gbp-manager/evidence/business-twin-03-3/closure';
const root = env.DEV_BASE_URL.replace(/\/$/, '');
const site = `${root}/dashboard/${env.DEV_TENANT_UUID}/locations/106`;
const problems = [];
const browser = await chromium.launch();
const page = await (await browser.newContext({ viewport: { width: 1440, height: 900 } })).newPage();
page.on('console', (m) => m.type() === 'error' && problems.push(`console: ${m.text()}`));
page.on('pageerror', (e) => problems.push(`page: ${e.message}`));
page.on('response', (r) => r.status() >= 400 && problems.push(`${r.status()} ${new URL(r.url()).pathname}`));
const settle = async () => { await page.waitForLoadState('networkidle'); await page.waitForTimeout(1000); };
const main = async () => (await page.locator('main').innerText()).replace(/\n{2,}/g, '\n');
const open = async (url) => { await page.goto(url, { waitUntil: 'networkidle' }); await settle(); return main(); };
const shot = async (name) => {
    for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: 900 }); await settle();
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        if (overflow > 1) problems.push(`sideways scroll ${overflow}px ${name} ${width}`);
        await page.screenshot({ path: `${out}/screens/${name}-${width}.png`, fullPage: true });
    }
    await page.setViewportSize({ width: 1440, height: 900 });
};
const state = async (label) => {
    const home = await open(`${site}/overview`); await shot(`${label}-home`);
    const opportunities = await open(`${site}/opportunities`); await shot(`${label}-opportunities`);
    await open(`${site}/overview`);
    await page.locator('.fi-sidebar').getByRole('link', { name: 'Businesses & Locations' }).first().click();
    await settle();
    const businessesUrl = new URL(page.url()).pathname;
    const businesses = await main(); await shot(`${label}-businesses`);
    const line = (text) => text.split('\n').filter((l) => /\b\d+\b.*(need|open|answer|item|recommendation)|(need|open|item|recommendation)[^\n]*\b\d+\b/i.test(l)).slice(0, 6);
    return { businessesUrl, businessesExcerpt: businesses.slice(0, 700), home: line(home), opportunities_items: (opportunities.match(/^Later$/gm) ?? []).length, opportunities, businesses: line(businesses) };
};

await page.goto(`${root}/login`);
await page.fill('input[type=email]', env.DEV_EMAIL);
await page.fill('input[type=password]', env.DEV_PASSWORD);
await Promise.all([page.waitForURL((u) => !u.pathname.endsWith('/login')), page.click('button[type=submit]')]);
const before = await state('before');
await open(`${site}/opportunities`);
const title = 'Confirm primary category';
await page.locator('main').getByText(title).first().waitFor();
// The "Later" button that follows the item's title.
await page.locator(`xpath=//main//*[contains(normalize-space(text()),"${title}")]/following::button[normalize-space(.)="Later"][1]`).click();
await settle();
const after = await state('after-later');
const results = { revision: process.env.REV, businesses_url: after.businessesUrl, businesses_before: before.businessesExcerpt, businesses_after: after.businessesExcerpt, item: title, before: { home: before.home, opportunities_items: before.opportunities_items, businesses: before.businesses },
    after: { home: after.home, opportunities_items: after.opportunities_items, businesses: after.businesses }, item_listed_after_reload: after.opportunities.includes(title) };
results.other_workspace_status = (await page.goto(`${root}/dashboard/${env.DEV_TENANT_UUID}/locations/75/overview`)).status();
results.customer_admin_status = (await page.goto(`${root}/admin/business-managers`)).status();
results.problems = problems.filter((p) => !/\b(404|403)\b/.test(p));
fs.writeFileSync(`${out}/later-results.json`, JSON.stringify(results, null, 2));
console.log(JSON.stringify(results, null, 1));
await browser.close();
