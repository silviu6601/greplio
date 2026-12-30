// Signed-in DEV check: "Later" hides a recommendation and stays hidden after a reload.
import { chromium } from 'playwright';
import fs from 'node:fs';

const env = Object.fromEntries(fs.readFileSync('.env.playwright', 'utf8').split('\n')
    .filter((line) => /^[A-Z_0-9]+=/.test(line)).map((line) => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1).replace(/^["']|["']$/g, '')]));
const out = 'docs/ai-gbp-manager/evidence/business-twin-03-1';
const root = env.DEV_BASE_URL.replace(/\/$/, '');
const problems = [];
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 390, height: 740 } });
page.on('console', (m) => m.type() === 'error' && problems.push(`console: ${m.text()}`));
page.on('response', (r) => r.status() >= 400 && problems.push(`${r.status()} response`));
await page.goto(`${root}/login`);
await page.fill('input[type=email]', env.DEV_EMAIL);
await page.fill('input[type=password]', env.DEV_PASSWORD);
await Promise.all([page.waitForURL((u) => !u.pathname.endsWith('/login')), page.click('button[type=submit]')]);
const url = `${root}/dashboard/${env.DEV_TENANT_UUID}/locations/106/opportunities`;
await page.goto(url, { waitUntil: 'networkidle' });
const items = page.locator('li[wire\\:key^="recommendation-"]');
const before = await items.locator('p.font-semibold').allInnerTexts();
await items.first().getByRole('button', { name: 'Later' }).click();
await page.getByText('I will bring this back').first().waitFor();
await page.reload({ waitUntil: 'networkidle' });
const after = await items.locator('p.font-semibold').allInnerTexts();
await page.screenshot({ path: `${out}/opportunities-after-later-390.png`, fullPage: true });
fs.writeFileSync(`${out}/decision.json`, JSON.stringify({ at: new Date().toISOString(), before, after, problems }, null, 2));
console.log(JSON.stringify({ before, after, problems }, null, 2));
await browser.close();
