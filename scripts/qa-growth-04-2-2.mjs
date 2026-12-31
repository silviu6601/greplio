// Signed-in DEV verification for GROWTH-04.2.2. Read-only; the only state change is the
// owner-visible "Check my opportunities now" cycle, which uses retained evidence and never buys.
import { chromium } from 'playwright';
import fs from 'node:fs';

const readEnv = (file) => Object.fromEntries(fs.readFileSync(file, 'utf8').split('\n')
    .filter((l) => /^[A-Z_]+=/.test(l))
    .map((l) => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1).trim().replace(/^["']|["']$/g, '')]));
const env = readEnv('.env.playwright');
const base = env.DEV_BASE_URL.replace(/\/$/, '');
const tenant = env.DEV_TENANT_UUID;
const location = 106;
const out = 'docs/ai-gbp-manager/evidence/growth-04-2-2/dev-walkthrough/screenshots';
fs.mkdirSync(out, { recursive: true });

const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
const problems = [];
page.on('console', (m) => m.type() === 'error' && problems.push(`console ${new URL(page.url()).pathname} ${m.text().slice(0, 160)}`));
page.on('pageerror', (e) => problems.push(`pageerror ${new URL(page.url()).pathname} ${e.message.slice(0, 160)}`));
page.on('response', (r) => r.status() >= 400 && problems.push(`${r.status()} ${r.url().split('?')[0]}`));
const settle = async () => { await page.waitForLoadState('networkidle').catch(() => {}); await page.waitForTimeout(600); };
const open = async (p) => { await page.goto(base + p, { waitUntil: 'domcontentloaded' }); await settle(); };

await open('/login');
await page.fill('input[type=email]', env.DEV_EMAIL);
await page.fill('input[type=password]', env.DEV_PASSWORD);
await Promise.all([page.waitForURL((u) => !u.pathname.endsWith('/login')), page.click('button[type=submit]')]);
await settle();

// Re-run the owner-visible cycle so the new interpretation/measurement semantics are persisted.
const opportunitiesPath = `/dashboard/${tenant}/locations/${location}/opportunities`;
await open(opportunitiesPath);
const runButton = page.getByRole('button', { name: /Check my opportunities now/i });
if (await runButton.count()) {
    await runButton.click();
    await settle();
    await page.reload({ waitUntil: 'domcontentloaded' });
    await settle();
}

const screens = [
    ['home', `/dashboard/${tenant}`],
    ['keywords', `/dashboard/${tenant}/locations/${location}/keywords`],
    ['opportunities', opportunitiesPath],
    ['competitors', `/dashboard/${tenant}/locations/${location}/competitors`],
    ['rankings', `/dashboard/${tenant}/locations/${location}/rankings`],
];
const widths = [1440, 768, 390, 320];
const states = {};

for (const [name, pathname] of screens) {
    states[name] = {};
    for (const width of widths) {
        await page.setViewportSize({ width, height: width < 768 ? 740 : 900 });
        await open(pathname);
        const text = (await page.locator('main').innerText().catch(() => '')).replace(/\n{2,}/g, '\n');
        states[name][width] = {
            overflow: await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth),
            text: text.slice(0, 5000),
        };
        await page.screenshot({ path: `${out}/${name}-${width}.png`, fullPage: true });
    }
}

const checks = {
    rankings_not_zero_of_zero: !/(top three[^\n]*0 of 0)/i.test(states.rankings[1440].text),
    rankings_not_measured_visible: /not measured/i.test(states.rankings[1440].text),
    no_geographic_service_questions: !/do you offer\s*[“"]?cabinet stomatologic iași/i.test(
        states.opportunities[1440].text + states.keywords[1440].text,
    ),
    demand_not_up_to_date_when_unmeasured: !/local search research is up to date/i.test(states.home[1440].text),
    map_positions_not_falsely_current: !/map positions:\s*measured/i.test(states.opportunities[1440].text),
    map_positions_not_measured_yet: /map positions:\s*not measured yet/i.test(states.opportunities[1440].text),
    no_english_service_questions: !/(do you offer\s*[“"]?(root canal specialist|emergency dental care|dental services))/i.test(states.opportunities[1440].text),
};

// The retained failed scan must be labelled Unavailable inside the SVG, not "Not shown".
await page.setViewportSize({ width: 1440, height: 900 });
await open(`/dashboard/${tenant}/locations/${location}/rankings`);
checks.svg_unavailable_titles = await page.evaluate(() => [...document.querySelectorAll('#map-grid svg title')]
    .map((node) => node.textContent)
    .filter((text) => /unavailable/i.test(text || '')).length > 0);

// Following a competitor gap must land on the exact persisted opportunity and show its id.
await open(`/dashboard/${tenant}/locations/${location}/competitors`);
const gapLink = page.locator('a[href*="opportunity="]').first();
if (await gapLink.count()) {
    await gapLink.click();
    await settle();
    checks.competitor_gap_opens_exact_opportunity = /opportunity=\d+/.test(page.url())
        && /the recommendation you asked about/i.test(await page.locator('main').innerText())
        && /opportunity #\d+/i.test(await page.locator('main').innerText());
} else {
    checks.competitor_gap_opens_exact_opportunity = false;
}

fs.writeFileSync('docs/ai-gbp-manager/evidence/growth-04-2-2/dev-walkthrough/walkthrough.json', JSON.stringify({
    generatedAt: new Date().toISOString(),
    target: 'dev',
    baseURL: base,
    location: 106,
    states,
    checks,
    problem_count: problems.length,
    problems: problems.slice(0, 50),
}, null, 2));

console.log(JSON.stringify({ checks, problem_count: problems.length, problems: problems.slice(0, 15) }, null, 2));
await browser.close();
