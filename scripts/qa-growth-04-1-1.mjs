// Signed-in DEV verification of the API-first connected keyword pipeline:
// Home, Keyword Research, Competitor Intelligence, Growth Opportunities and
// Business Twin at 1440/768/390/320 px, plus a PDF of the report. Read-only.
import { chromium } from 'playwright';
import fs from 'node:fs';
import path from 'node:path';

const readEnv = (file) => Object.fromEntries(fs.readFileSync(file, 'utf8').split('\n')
    .filter((l) => /^[A-Z_]+=/.test(l))
    .map((l) => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1).trim().replace(/^["']|["']$/g, '')]));
const env = readEnv('.env.playwright');
const base = env.DEV_BASE_URL.replace(/\/$/, '');
const tenant = env.DEV_TENANT_UUID;
const location = 106;
const out = 'docs/ai-gbp-manager/evidence/growth-04-1-1/screens';
fs.mkdirSync(out, { recursive: true });

const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
const problems = [];
page.on('console', (m) => m.type() === 'error' && problems.push(`console ${new URL(page.url()).pathname} ${m.text().slice(0, 160)}`));
page.on('pageerror', (e) => problems.push(`pageerror ${new URL(page.url()).pathname} ${e.message.slice(0, 160)}`));
page.on('response', (r) => r.status() >= 400 && problems.push(`${r.status()} ${r.url().split('?')[0]}`));
const settle = async () => { await page.waitForLoadState('networkidle').catch(() => {}); await page.waitForTimeout(600); };
const open = async (p) => { await page.goto(base + p, { waitUntil: 'domcontentloaded' }); await settle(); };
const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);

await open('/login');
await page.fill('input[type=email]', env.DEV_EMAIL);
await page.fill('input[type=password]', env.DEV_PASSWORD);
await Promise.all([page.waitForURL((u) => !u.pathname.endsWith('/login')), page.click('button[type=submit]')]);
await settle();

const pages = [
    ['home', `/dashboard/${tenant}`],
    ['keywords', `/dashboard/${tenant}/locations/${location}/keywords`],
    ['competitors', `/dashboard/${tenant}/locations/${location}/competitors`],
    ['opportunities', `/dashboard/${tenant}/locations/${location}/opportunities`],
    ['business-twin', `/dashboard/${tenant}/locations/${location}/business-twin`],
];
const widths = [1440, 768, 390, 320];
const states = {};

for (const [name, pathname] of pages) {
    states[name] = {};
    for (const width of widths) {
        await page.setViewportSize({ width, height: width < 768 ? 740 : 900 });
        await open(pathname);
        states[name][width] = { overflow: await overflow(), heading: (await page.locator('main').innerText().catch(() => '')).replace(/\n{2,}/g, '\n').slice(0, 300) };
        await page.screenshot({ path: `${out}/${name}-${width}.png`, fullPage: true });
    }
}

// Standalone PDF from the application-generated report HTML.
const htmlPath = path.resolve('docs/ai-gbp-manager/evidence/growth-04-1-1/report.html');
await page.setViewportSize({ width: 1440, height: 900 });
await page.goto('file://' + htmlPath, { waitUntil: 'load' });
await page.waitForTimeout(500);
await page.pdf({ path: 'docs/ai-gbp-manager/evidence/growth-04-1-1/report.pdf', format: 'A4', printBackground: true });

fs.writeFileSync(`${out}/results.json`, JSON.stringify({ states, problem_count: problems.length, problems: problems.slice(0, 40) }, null, 2));
console.log(JSON.stringify({ pages: Object.keys(states), problem_count: problems.length, problems: problems.slice(0, 15) }, null, 2));
await browser.close();
