// Read-only walk of every customer and admin screen on DEV. Clicks nothing that writes and buys nothing.
import { chromium } from 'playwright';
import fs from 'node:fs';

const env = (file) => Object.fromEntries(fs.readFileSync(file, 'utf8').split('\n').filter((l) => /^[A-Z_]+=/.test(l))
  .map((l) => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1).trim().replace(/^["']|["']$/g, '')]));
const login = env('.env.playwright');
const base = login.DEV_BASE_URL.replace(/\/$/, '');
const out = 'docs/ai-gbp-manager/evidence/project-investigation-2026-12-30';
const browser = await chromium.launch();
const results = [];
const walk = async (area, email, password, start, pick) => {
  const page = await (await browser.newContext({ viewport: { width: 1440, height: 900 } })).newPage();
  let problems = [];
  page.on('console', (m) => m.type() === 'error' && problems.push(`console ${m.text().slice(0, 160)}`));
  page.on('pageerror', (e) => problems.push(`pageerror ${e.message.slice(0, 160)}`));
  page.on('response', (r) => r.status() >= 400 && problems.push(`${r.status()} ${new URL(r.url()).pathname}`));
  const settle = async () => { await page.waitForLoadState('networkidle'); await page.waitForTimeout(1000); };
  await page.goto(`${base}/login`, { waitUntil: 'networkidle' });
  await page.fill('input[type=email]', email);
  await page.fill('input[type=password]', password);
  await page.click('button[type=submit]');
  await settle();
  await page.goto(`${base}${start}`, { waitUntil: 'networkidle' });
  await settle();
  const links = [...new Set(await page.locator('.fi-sidebar a[href]').evaluateAll((a) => a.map((x) => x.href)))].filter(pick);
  for (const width of [1440, 390]) {
    await page.setViewportSize({ width, height: 900 });
    for (const href of links) {
      problems = [];
      const response = await page.goto(href, { waitUntil: 'networkidle' });
      await settle();
      const path = new URL(href).pathname.split('/').slice(area === 'customer' ? 3 : 2).join('/') || 'home';
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
      const text = (await page.locator('main').innerText()).replace(/\s+/g, ' ').slice(0, 900);
      const shot = `screens/${area}-${path.replace(/[^a-z0-9]+/gi, '-')}-${width}.jpg`;
      await page.screenshot({ path: `${out}/${shot}`, fullPage: true, type: 'jpeg', quality: 60 });
      results.push({ area, path, width, status: response.status(), overflow, problems: [...new Set(problems)], shot, text });
    }
  }
};
await walk('customer', login.DEV_EMAIL, login.DEV_PASSWORD, '/dashboard', (h) => h.includes('/dashboard/'));
await walk('admin', 'team@greplio.com', env('.env').ADMIN_PASS, '/admin/ai-tasks', (h) => /\/admin\/(ai|business|profile|comprehensive|prospect)/.test(h));
await browser.close();
fs.writeFileSync(`${out}/screens.json`, JSON.stringify(results, null, 2));
console.log('pages', results.length, 'non-200', results.filter((r) => r.status !== 200).length, 'overflow', results.filter((r) => r.overflow > 0).length, 'with problems', results.filter((r) => r.problems.length).map((r) => `${r.area}/${r.path}@${r.width}: ${r.problems[0]}`));
for (const r of results.filter((x) => x.width === 1440)) console.log(`## ${r.area}/${r.path}: ${r.text.slice(0, 420)}`);
