// Signed-in DEV verification of the GROWTH-04.1 customer journey on an existing
// US retained-data QA location: Keyword Research, Growth Opportunities and Home.
import { chromium } from 'playwright';
import fs from 'node:fs';

const env = (file) => Object.fromEntries(fs.readFileSync(file, 'utf8').split('\n')
    .filter((l) => /^[A-Z_]+=/.test(l))
    .map((l) => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1).trim().replace(/^["']|["']$/g, '')]));
const base = env('.env.playwright').DEV_BASE_URL.replace(/\/$/, '');
const tenant = 'd2140bba-dbf2-4184-8cf2-7980e8c659b6';
const location = 80;
const out = 'docs/ai-gbp-manager/evidence/growth-04-1/screens';
fs.mkdirSync(out, { recursive: true });

const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
const problems = [];
page.on('console', (m) => m.type() === 'error' && problems.push(`console ${new URL(page.url()).pathname} ${m.text().slice(0, 180)}`));
page.on('pageerror', (e) => problems.push(`pageerror ${new URL(page.url()).pathname} ${e.message.slice(0, 180)}`));
page.on('response', (r) => r.status() >= 400 && problems.push(`${r.status()} ${r.url().split('?')[0]}`));
const settle = async () => { await page.waitForLoadState('networkidle').catch(() => {}); await page.waitForTimeout(700); };
const open = async (path) => { await page.goto(base + path, { waitUntil: 'domcontentloaded' }); await settle(); };
const text = async () => (await page.locator('main').innerText().catch(() => '')).replace(/\n{2,}/g, '\n');
const shot = async (name) => page.screenshot({ path: `${out}/${name}.png`, fullPage: true });
const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);

await open('/login');
await page.fill('input[type=email]', env('.env.playwright').DEV_EMAIL);
await page.fill('input[type=password]', env('.env.playwright').DEV_PASSWORD);
await Promise.all([page.waitForURL((u) => !u.pathname.endsWith('/login')), page.click('button[type=submit]')]);
await settle();

const keywordPath = `/dashboard/${tenant}/locations/${location}/keywords`;
const states = {};

await open(keywordPath);
const keywordText = await text();
states.keywords = {
    rows: await page.locator('table tbody tr').count().catch(() => 0),
    overflow: await overflow(),
    has_search_table: /Searches per month|Be seen more|Showing well|Needs your answer|New idea|Left out/i.test(keywordText),
    excerpt: keywordText.slice(0, 2600),
};
await shot('us-keywords-1440');

await page.setViewportSize({ width: 390, height: 740 });
await open(keywordPath);
states.keywords_390 = { overflow: await overflow(), excerpt: (await text()).slice(0, 1000) };
await shot('us-keywords-390');

await page.setViewportSize({ width: 1440, height: 900 });
await open(`/dashboard/${tenant}/locations/${location}/opportunities`);
states.opportunities = { overflow: await overflow(), excerpt: (await text()).slice(0, 2200) };
await shot('us-opportunities-1440');

await open(`/dashboard/${tenant}`);
states.home = { overflow: await overflow(), excerpt: (await text()).slice(0, 2200) };
await shot('us-home-1440');

fs.writeFileSync(`${out}/us-results.json`, JSON.stringify({ signed_in_path: new URL(page.url()).pathname, states, problem_count: problems.length, problems: problems.slice(0, 30) }, null, 2));
console.log(JSON.stringify({ keywords: { rows: states.keywords.rows, has_search_table: states.keywords.has_search_table }, opportunities_overflow: states.opportunities.overflow, problem_count: problems.length, problems: problems.slice(0, 12) }, null, 2));
await browser.close();
