// Surface rule check on DEV (docs/ai-gbp-manager/UI-UX-PRINCIPLES.md, "Surfaces").
// Reads computed colours. Needs DEV_BASE_URL, DEV_EMAIL and DEV_PASSWORD from .env.playwright.
import { chromium } from 'playwright';
import fs from 'node:fs';

const env = Object.fromEntries(fs.readFileSync(new URL('../.env.playwright', import.meta.url), 'utf8')
    .split('\n').filter((line) => line.includes('=') && !line.startsWith('#'))
    .map((line) => [line.slice(0, line.indexOf('=')).trim(), line.slice(line.indexOf('=') + 1).trim().replace(/^["']|["']$/g, '')]));
const base = env.DEV_BASE_URL.replace(/\/$/, '');
const screens = ['overview', 'opportunities', 'weekly', 'keywords', 'competitors', 'rankings', 'business-profile', 'profile', 'categories', 'services', 'products', 'reviews', 'review-growth', 'content', 'photos', 'guard', 'performance', 'reports', 'access'];
const workspace = ['dashboard', 'users', 'invitations', 'invitations/create', 'subscriptions', 'transactions', 'orders', 'tenant-settings', 'my-profile'];

const probe = () => {
    const white = (c) => c === 'rgb(255, 255, 255)' || c.startsWith('oklch(1 0 ');
    const clear = (c) => c === 'rgba(0, 0, 0, 0)' || c === 'transparent';
    const under = (e) => { for (; e; e = e.parentElement) { const c = getComputedStyle(e).backgroundColor; if (!clear(c)) return c; } return 'none'; };
    const problems = [];
    const page = getComputedStyle(document.body).backgroundColor;
    if (page !== 'rgb(247, 247, 248)') problems.push(`page background ${page}`);
    for (const e of document.querySelectorAll('main *')) {
        const r = e.getBoundingClientRect(), s = getComputedStyle(e);
        if (r.width === 0 || s.visibility === 'hidden' || e.closest('button, .fi-btn, .fi-badge, svg, .fi-modal, .fi-dropdown-panel, .fi-pagination')) continue;
        if (e.matches('input:not([type=hidden]):not([type=checkbox]):not([type=radio]), textarea, select')) {
            const box = e.closest('.fi-input-wrp') ?? e;
            if (!white(under(box.parentElement))) problems.push(`field not on white: ${e.name || e.id || e.tagName}`);
            continue;
        }
        const bordered = ['Top', 'Right', 'Bottom', 'Left'].every((d) => parseFloat(s[`border${d}Width`]) > 0 && !clear(s[`border${d}Color`])) || /0px 0px 0px 1px/.test(s.boxShadow);
        if (bordered && r.width >= 120 && r.height >= 36 && !e.matches('input, select, textarea, label, table, img, .fi-input-wrp') && !e.closest('.fi-input-wrp') && !white(s.backgroundColor) && !e.matches('.grid > div.rounded')) {
            problems.push(`box ${s.backgroundColor}: ${e.innerText.trim().replace(/\s+/g, ' ').slice(0, 50)}`);
        }
    }
    if (document.documentElement.scrollWidth > innerWidth) problems.push('sideways scroll');
    return problems;
};

const browser = await chromium.launch();
let failures = 0, loads = 0;
for (const width of [320, 390, 768, 1440]) {
    const page = await (await browser.newContext({ viewport: { width, height: 900 } })).newPage();
    await page.goto(`${base}/login`);
    await page.locator('input[type=email]').fill(env.DEV_EMAIL);
    await page.locator('input[type=password]').fill(env.DEV_PASSWORD);
    await page.locator('button[type=submit]').first().click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await page.goto(`${base}/dashboard`);
    const tenant = new URL(page.url()).pathname.split('/')[2];
    await page.goto(`${base}/dashboard/${tenant}/dashboard`);
    const location = (await page.locator('a[href*="/locations/"]').first().getAttribute('href')).match(/locations\/\d+/)[0];
    for (const path of [...workspace, ...screens.map((s) => `${location}/${s}`)]) {
        const response = await page.goto(`${base}/dashboard/${tenant}/${path}`);
        await page.waitForLoadState('networkidle');
        loads++;
        const problems = response.status() === 200 ? await page.evaluate(probe) : [`status ${response.status()}`];
        if (problems.length) { failures++; console.log(width, path, problems.slice(0, 4)); }
    }
    await page.context().close();
}
await browser.close();
console.log(`${loads} page loads, ${failures} with problems`);
process.exit(failures ? 1 : 0);
