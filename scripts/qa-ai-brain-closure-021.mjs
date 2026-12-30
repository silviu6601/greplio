// Signed-in DEV verification of AI-BRAIN-CLOSURE-02.1: cost accounting, module
// prompt drafts and AI history. Read-only; it never activates or approves anything.
import { chromium } from 'playwright';
import fs from 'node:fs';

const env = (file) => Object.fromEntries(fs.readFileSync(file, 'utf8').split('\n')
    .filter((l) => /^[A-Z_]+=/.test(l))
    .map((l) => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1).trim().replace(/^["']|["']$/g, '')]));
const base = env('.env.playwright').DEV_BASE_URL.replace(/\/$/, '');
const out = 'docs/ai-gbp-manager/evidence/business-twin-03-3/closure/screens-02.1';
fs.mkdirSync(out, { recursive: true });

const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
const problems = [];
page.on('console', (m) => m.type() === 'error' && problems.push(`console ${new URL(page.url()).pathname} ${m.text().slice(0, 180)}`));
page.on('pageerror', (e) => problems.push(`pageerror ${new URL(page.url()).pathname} ${e.message.slice(0, 180)}`));
page.on('response', (r) => r.status() >= 400 && problems.push(`${r.status()} ${r.url().split('?')[0]}`));
const settle = async () => { await page.waitForLoadState('networkidle'); await page.waitForTimeout(1000); };
const open = async (path) => { await page.goto(base + path, { waitUntil: 'networkidle' }); await settle(); };
const text = async () => (await page.locator('main').innerText()).replace(/\n{2,}/g, '\n').replace(/[\w.+-]+@[\w-]+\.\w+/g, '[email]');
const shot = async (name) => page.screenshot({ path: `${out}/${name}.png`, fullPage: true });
const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);

await open('/login');
await page.fill('input[type=email]', 'team@greplio.com');
await page.fill('input[type=password]', env('.env').ADMIN_PASS);
await Promise.all([page.waitForURL((u) => !u.pathname.endsWith('/login')), page.click('button[type=submit]')]);
await settle();

const results = { signed_in_path: new URL(page.url()).pathname, pages: {}, problems };
for (const [name, path] of Object.entries({
    brain: '/admin/ai-brain',
    history: '/admin/ai-history',
    local_ranking: '/admin/ai-brain/local_ranking',
    competitor_intelligence: '/admin/ai-brain/competitor_intelligence',
    business_manager: '/admin/ai-brain/business_manager',
})) {
    await open(path);
    const t = await text();
    results.pages[name] = {
        overflow: await overflow(),
        text: t.slice(0, 4000),
        has_research_prompt_draft: /Evidence research|research prompt|draft/i.test(t),
        has_cost_0_30: /0\.30|0\.300/i.test(t),
    };
    await shot(name);
}

await page.setViewportSize({ width: 390, height: 740 });
await open('/admin/ai-brain');
results.pages.brain_390 = { overflow: await overflow() };
await shot('brain-390');

fs.writeFileSync(`${out}/results.json`, JSON.stringify(results, null, 2));
console.log(JSON.stringify({ pages: Object.keys(results.pages), problem_count: problems.length, problems: problems.slice(0, 20) }, null, 2));
await browser.close();
