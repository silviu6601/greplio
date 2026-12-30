// Signed-in DEV check for BUSINESS-TWIN-03.1. MODE=refresh also presses "Refresh now" once.
import { chromium } from 'playwright';
import fs from 'node:fs';

const env = Object.fromEntries(fs.readFileSync('.env.playwright', 'utf8').split('\n')
    .filter((line) => /^[A-Z_0-9]+=/.test(line)).map((line) => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1).replace(/^["']|["']$/g, '')]));
const out = process.env.OUT ?? 'docs/ai-gbp-manager/evidence/business-twin-03-1';
const location = process.env.LOCATION ?? '106';
const base = `${env.DEV_BASE_URL.replace(/\/$/, '')}/dashboard/${env.DEV_TENANT_UUID}/locations/${location}`;
const problems = [];
const results = {};

const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 900 }, timezoneId: 'Europe/Bucharest' });
page.on('console', (m) => m.type() === 'error' && problems.push(`console: ${m.text()}`));
page.on('pageerror', (e) => problems.push(`page: ${e.message}`));
page.on('response', (r) => r.status() >= 400 && problems.push(`${r.status()} ${new URL(r.url()).pathname}`));

await page.goto(`${env.DEV_BASE_URL.replace(/\/$/, '')}/login`);
await page.fill('input[type=email]', env.DEV_EMAIL);
await page.fill('input[type=password]', env.DEV_PASSWORD);
await Promise.all([page.waitForURL((u) => !u.pathname.endsWith('/login')), page.click('button[type=submit]')]);

const open = async (path) => {
    await page.goto(`${base}/${path}`, { waitUntil: 'networkidle' });
    return (await page.locator('main').innerText()).replace(/\n{2,}/g, '\n');
};

if (process.env.MODE === 'refresh') {
    await open('business-twin');
    await page.getByRole('button', { name: 'Refresh now' }).click();
    await page.getByText('Refresh started').first().waitFor();
    await page.waitForTimeout(150000);
}

const screens = {
    home: 'overview', opportunities: 'opportunities', profile: 'profile', twin: 'business-twin', public: 'business-twin?tab=public',
    authorized: 'business-twin?tab=authorized', history: 'business-twin?tab=history', ai: 'business-twin?tab=ai', json: 'business-twin?tab=json', reviews: 'reviews',
};

for (const width of [1440, 768, 390, 320]) {
    await page.setViewportSize({ width, height: width > 700 ? 900 : 740 });
    for (const [name, path] of Object.entries(screens)) {
        const text = await open(path);
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        if (overflow > 1) problems.push(`sideways scroll ${overflow}px on ${name} at ${width}`);
        if (width === 1440) results[name] = text;
        if ([1440, 390].includes(width) || ['home', 'opportunities'].includes(name)) {
            await page.screenshot({ path: `${out}/${name}-${width}.png`, fullPage: name !== 'json' });
        }
    }
}

// Home leads to the same recommendations.
await page.setViewportSize({ width: 390, height: 740 });
await open('overview');
await page.getByRole('link', { name: 'See all opportunities' }).or(page.getByRole('button', { name: 'See all opportunities' })).first().click();
await page.waitForURL(/opportunities/);
await page.waitForLoadState('networkidle');
results.seeAll = (await page.locator('main').innerText()).replace(/\n{2,}/g, '\n');

// Negative case: a business of another workspace.
const foreign = await page.goto(`${base.replace(/locations\/\d+$/, 'locations/1')}/opportunities`);
results.foreignStatus = foreign.status();

fs.writeFileSync(`${out}/results.json`, JSON.stringify({ at: new Date().toISOString(), problems, results }, null, 2));
console.log(JSON.stringify({ problems, foreign: results.foreignStatus }, null, 2));
await browser.close();
