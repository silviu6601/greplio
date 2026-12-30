// Signed-in administrator check on DEV. Login comes from the gitignored env files and is never printed.
import { chromium } from 'playwright';
import fs from 'node:fs';

const env = (file) => Object.fromEntries(fs.readFileSync(file, 'utf8').split('\n').filter((l) => /^[A-Z_]+=/.test(l))
  .map((l) => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1).trim().replace(/^["']|["']$/g, '')]));
const base = env('.env.playwright').DEV_BASE_URL.replace(/\/$/, '');
const out = 'docs/ai-gbp-manager/evidence/business-twin-03-3/closure/screens';
const paths = (process.argv[2] ?? '/admin/ai-tasks,/admin/ai-providers,/admin/ai-brain,/admin/ai-history,/admin/business-managers').split(',');
const browser = await chromium.launch();
const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
const page = await context.newPage();
const problems = [];
page.on('console', (m) => m.type() === 'error' && problems.push(`console ${page.url()} ${m.text().slice(0, 160)}`));
page.on('pageerror', (e) => problems.push(`pageerror ${page.url()} ${e.message.slice(0, 160)}`));
page.on('response', (r) => r.status() >= 400 && problems.push(`${r.status()} ${r.url().split('?')[0]}`));
await page.goto(`${base}/login`, { waitUntil: 'networkidle' });
await page.fill('input[type=email]', 'team@greplio.com');
await page.fill('input[type=password]', env('.env').ADMIN_PASS);
await page.click('button[type=submit]');
await page.waitForLoadState('networkidle');
console.log('after login:', new URL(page.url()).pathname);
for (const path of paths) {
  const response = await page.goto(base + path, { waitUntil: 'networkidle' });
  const name = path.replace(/^\/admin\/?/, '').replace(/[^a-z0-9]+/gi, '-') || 'home';
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  console.log(`\n=== ${path} ${response.status()} overflow=${overflow}`);
  console.log((await page.locator('main').innerText()).replace(/\n{2,}/g, '\n').replace(/[\w.+-]+@[\w-]+\.\w+/g, '[email]').slice(0, Number(process.argv[3] ?? 1200)));
  await page.screenshot({ path: `${out}/admin-${name}.png` });
}
console.log('\nproblems:', problems.length ? problems.slice(0, 10) : 'none');
await context.storageState({ path: '/tmp/claude-0/s/866026666127/scratchpad/admin-state.json' });
await browser.close();
