// Signed-in DEV verification of GROWTH-04.1: automatic keyword research.
// The first visit to Keyword Research starts the first analysis without a click.
// Read-only apart from that owner-authorized automatic first analysis.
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

const keywordPath = `/dashboard/${tenant}/locations/${location}/keywords`;
const states = {};

await open(keywordPath);
const initial = await text();
states.initial = {
    started_automatically: /I am analyzing your business/i.test(initial) || /No searches yet/i.test(initial),
    shows_start_research_button: /Start research/i.test(initial),
    overflow: await overflow(),
    excerpt: initial.slice(0, 1200),
};
await shot('keywords-1440-initial');

const deadline = Date.now() + 8 * 60 * 1000;
let final = initial;
while (Date.now() < deadline) {
    final = await text();
    if (/No searches yet|Searches per month|Not checked yet|Be seen more|Showing well|Needs your answer|Left out/i.test(final)
        && !/I am analyzing your business/i.test(final)) {
        break;
    }
    if (/The analysis did not finish|New analyses are paused/i.test(final)) {
        break;
    }
    await page.waitForTimeout(12000);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await settle();
}

await settle();
final = await text();
const rows = await page.locator('table tbody tr').count().catch(() => 0);
states.ready = {
    has_search_table: rows > 0,
    table_rows: rows,
    overflow: await overflow(),
    excerpt: final.slice(0, 3500),
    failed_or_paused: /The analysis did not finish|New analyses are paused/i.test(final),
};
await shot('keywords-1440-ready');

await page.setViewportSize({ width: 390, height: 740 });
await open(keywordPath);
states.mobile = { overflow: await overflow(), excerpt: (await text()).slice(0, 1200) };
await shot('keywords-390');

await page.setViewportSize({ width: 1440, height: 900 });
await open(`/dashboard/${tenant}/locations/${location}/opportunities`);
states.opportunities = { overflow: await overflow(), excerpt: (await text()).slice(0, 2500) };
await shot('opportunities-1440');

await open(`/dashboard/${tenant}`);
states.home = { overflow: await overflow(), excerpt: (await text()).slice(0, 2500) };
await shot('home-1440');

fs.writeFileSync(`${out}/results.json`, JSON.stringify({ signed_in_path: new URL(page.url()).pathname, states, problem_count: problems.length, problems: problems.slice(0, 30) }, null, 2));
console.log(JSON.stringify({ initial: states.initial, ready: { rows: states.ready.table_rows, failed_or_paused: states.ready.failed_or_paused }, problem_count: problems.length, problems: problems.slice(0, 12) }, null, 2));
await browser.close();
