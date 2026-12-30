// Signed-in DEV verification of the Romanian connected-business keyword journey
// after the international address/language fix. Read-only; no Google writes.
import { chromium } from 'playwright';
import fs from 'node:fs';

const readEnv = (file) => Object.fromEntries(fs.readFileSync(file, 'utf8').split('\n')
    .filter((l) => /^[A-Z_]+=/.test(l))
    .map((l) => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1).trim().replace(/^["']|["']$/g, '')]));
const env = readEnv('.env.playwright');
const base = env.DEV_BASE_URL.replace(/\/$/, '');
const tenant = env.DEV_TENANT_UUID;
const location = 106;
const out = 'docs/ai-gbp-manager/evidence/growth-04-1/screens';
fs.mkdirSync(out, { recursive: true });

const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
const problems = [];
page.on('console', (m) => m.type() === 'error' && problems.push(`console ${new URL(page.url()).pathname} ${m.text().slice(0, 180)}`));
page.on('pageerror', (e) => problems.push(`pageerror ${new URL(page.url()).pathname} ${e.message.slice(0, 180)}`));
page.on('response', (r) => r.status() >= 400 && problems.push(`${r.status()} ${r.url().split('?')[0]}`));
const settle = async () => { await page.waitForLoadState('networkidle').catch(() => {}); await page.waitForTimeout(800); };
const open = async (path) => { await page.goto(base + path, { waitUntil: 'domcontentloaded' }); await settle(); };
const text = async () => (await page.locator('main').innerText().catch(() => '')).replace(/\n{2,}/g, '\n');
const shot = async (name) => page.screenshot({ path: `${out}/${name}.png`, fullPage: true });
const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);

await open('/login');
await page.fill('input[type=email]', env.DEV_EMAIL);
await page.fill('input[type=password]', env.DEV_PASSWORD);
await Promise.all([page.waitForURL((u) => !u.pathname.endsWith('/login')), page.click('button[type=submit]')]);
await settle();

const states = {};
const keywordPath = `/dashboard/${tenant}/locations/${location}/keywords`;
await open(keywordPath);
const keywordText = await text();
const rows = await page.locator('table tbody tr').count().catch(() => 0);
states.keywords = {
    has_search_table: rows > 0,
    table_rows: rows,
    romanian_searches: /stomatolog|stomatologic|cabinet stomatologic|medic stomatolog/i.test(keywordText),
    not_failed: !/The analysis did not finish|New analyses are paused/i.test(keywordText),
    overflow: await overflow(),
    excerpt: keywordText.slice(0, 2500),
};
await shot('ro-keywords-1440');

await page.setViewportSize({ width: 390, height: 740 });
await open(keywordPath);
states.keywords_390 = { overflow: await overflow(), excerpt: (await text()).slice(0, 1200) };
await shot('ro-keywords-390');

await page.setViewportSize({ width: 1440, height: 900 });
await open(`/dashboard/${tenant}/locations/${location}/opportunities`);
states.opportunities = { overflow: await overflow(), excerpt: (await text()).slice(0, 2200) };
await shot('ro-opportunities-1440');

await open(`/dashboard/${tenant}`);
states.home = { overflow: await overflow(), excerpt: (await text()).slice(0, 2200) };
await shot('ro-home-1440');

fs.writeFileSync(`${out}/ro-results.json`, JSON.stringify({
    signed_in_path: new URL(page.url()).pathname,
    states,
    problem_count: problems.length,
    problems: problems.slice(0, 30),
}, null, 2));
console.log(JSON.stringify({
    keywords: { rows: states.keywords.table_rows, romanian_searches: states.keywords.romanian_searches, not_failed: states.keywords.not_failed, overflow: states.keywords.overflow },
    keywords_390_overflow: states.keywords_390.overflow,
    opportunities_overflow: states.opportunities.overflow,
    home_overflow: states.home.overflow,
    problem_count: problems.length,
    problems: problems.slice(0, 12),
}, null, 2));
await browser.close();
