// Signed-in DEV verification for GROWTH-04.1.5: the corrected collection reliability revision,
// required customer screens at 1440/768/390/320 px, and search-language persistence. Read-only.
import { chromium } from 'playwright';
import fs from 'node:fs';

const readEnv = (file) => Object.fromEntries(fs.readFileSync(file, 'utf8').split('\n')
    .filter((l) => /^[A-Z_]+=/.test(l))
    .map((l) => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1).trim().replace(/^["']|["']$/g, '')]));
const env = readEnv('.env.playwright');
const base = env.DEV_BASE_URL.replace(/\/$/, '');
const tenant = env.DEV_TENANT_UUID;
const location = 106;
const out = 'docs/ai-gbp-manager/evidence/growth-04-1-5/dev-walkthrough/screenshots';
fs.mkdirSync(out, { recursive: true });

const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
const problems = [];
page.on('console', (m) => m.type() === 'error' && problems.push(`console ${new URL(page.url()).pathname} ${m.text().slice(0, 160)}`));
page.on('pageerror', (e) => problems.push(`pageerror ${new URL(page.url()).pathname} ${e.message.slice(0, 160)}`));
page.on('response', (r) => r.status() >= 400 && problems.push(`${r.status()} ${r.url().split('?')[0]}`));
const settle = async () => { await page.waitForLoadState('networkidle').catch(() => {}); await page.waitForTimeout(500); };
const open = async (p) => { await page.goto(base + p, { waitUntil: 'domcontentloaded' }); await settle(); };
const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);

await open('/login');
await page.fill('input[type=email]', env.DEV_EMAIL);
await page.fill('input[type=password]', env.DEV_PASSWORD);
await Promise.all([page.waitForURL((u) => !u.pathname.endsWith('/login')), page.click('button[type=submit]')]);
await settle();

const screens = [
    ['home', `/dashboard/${tenant}`],
    ['business-profile', `/dashboard/${tenant}/locations/${location}/business-profile`],
    ['categories', `/dashboard/${tenant}/locations/${location}/categories`],
    ['services', `/dashboard/${tenant}/locations/${location}/services`],
    ['keywords', `/dashboard/${tenant}/locations/${location}/keywords`],
    ['opportunities', `/dashboard/${tenant}/locations/${location}/opportunities`],
    ['competitors', `/dashboard/${tenant}/locations/${location}/competitors`],
    ['rankings', `/dashboard/${tenant}/locations/${location}/rankings`],
    ['business-twin', `/dashboard/${tenant}/locations/${location}/business-twin`],
];
const widths = [1440, 768, 390, 320];
const states = {};

for (const [name, pathname] of screens) {
    states[name] = {};
    for (const width of widths) {
        await page.setViewportSize({ width, height: width < 768 ? 740 : 900 });
        await open(pathname);
        const text = (await page.locator('main').innerText().catch(() => '')).replace(/\n{2,}/g, '\n');
        states[name][width] = { overflow: await overflow(), heading: text.slice(0, 240) };
        await page.screenshot({ path: `${out}/${name}-${width}.png`, fullPage: true });
    }
}

// Search-language persistence: save -> reload -> persisted -> restore, all on the location page.
const languagePath = `/dashboard/${tenant}/locations/${location}/business-profile`;
const saveLanguage = async (value) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await open(languagePath);
    await page.getByRole('button', { name: /Search language/i }).click();
    await settle();
    const select = page.getByLabel('Customer search language');
    await select.selectOption(value);
    await page.getByRole('button', { name: 'Submit' }).click();
    await settle();
    await page.reload({ waitUntil: 'domcontentloaded' });
    await settle();
    await page.getByRole('button', { name: /Search language/i }).click();
    await settle();
    const selected = await page.getByLabel('Customer search language').inputValue();
    await page.keyboard.press('Escape');
    return selected;
};
const languageScenario = { saved_en: await saveLanguage('en'), restored_ro: await saveLanguage('ro') };

fs.writeFileSync(`${out}/../walkthrough.json`, JSON.stringify({
    generatedAt: new Date().toISOString(),
    target: 'dev',
    baseURL: base,
    states,
    languageScenario,
    problem_count: problems.length,
    problems: problems.slice(0, 50),
}, null, 2));

console.log(JSON.stringify({ screens: Object.keys(states), languageScenario, problem_count: problems.length, problems: problems.slice(0, 15) }, null, 2));
await browser.close();
