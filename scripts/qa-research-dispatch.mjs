// Read-only signed-in check that the scheduled research runs show on the AI Brain module pages.
import { chromium } from 'playwright';
import fs from 'node:fs';

const env = (file) => Object.fromEntries(fs.readFileSync(file, 'utf8').split('\n').filter((l) => /^[A-Z_]+=/.test(l))
  .map((l) => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1).trim().replace(/^["']|["']$/g, '')]));
const base = env('.env.playwright').DEV_BASE_URL.replace(/\/$/, '');
const out = 'public/ui-review/project-investigation-2026-12-30/screens';
const browser = await chromium.launch();
const page = await (await browser.newContext()).newPage();
const problems = [];
page.on('console', (m) => m.type() === 'error' && problems.push(m.text().slice(0, 160)));
page.on('response', (r) => r.status() >= 400 && problems.push(`${r.status()} ${new URL(r.url()).pathname}`));
await page.goto(`${base}/login`, { waitUntil: 'networkidle' });
await page.fill('input[type=email]', 'team@greplio.com');
await page.fill('input[type=password]', env('.env').ADMIN_PASS);
await page.click('button[type=submit]');
await page.waitForLoadState('networkidle');
for (const width of [1440, 390]) {
  await page.setViewportSize({ width, height: 900 });
  for (const module of ['prospect_intelligence', 'local_search']) {
    await page.goto(`${base}/admin/ai-brain/${module}`, { waitUntil: 'networkidle' });
    await page.waitForTimeout(1200);
    const text = (await page.locator('main').innerText()).replace(/\s+/g, ' ');
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    console.log(width, module, 'overflow', overflow, '| deepseek shown', /deepseek/i.test(text), '|', text.match(/.{0,60}(Dec 30|2026-12-30).{0,100}/)?.[0] ?? 'no run dated today visible');
    await page.screenshot({ path: `${out}/after-fix-${module}-${width}.jpg`, fullPage: true, type: 'jpeg', quality: 60 });
  }
}
console.log('problems:', problems.length ? problems.slice(0, 5) : 'none');
await browser.close();
