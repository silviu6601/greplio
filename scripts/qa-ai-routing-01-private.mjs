// Signed-in DEV check that private-data tasks run on DeepSeek (owner decision, 30 December 2026). Publishes nothing.
import { chromium } from 'playwright';
import fs from 'node:fs';

const env = (file) => Object.fromEntries(fs.readFileSync(file, 'utf8').split('\n').filter((l) => /^[A-Z_]+=/.test(l))
  .map((l) => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1).trim().replace(/^["']|["']$/g, '')]));
const base = env('.env.playwright').DEV_BASE_URL.replace(/\/$/, '');
const out = 'docs/ai-gbp-manager/evidence/ai-routing-01/screens';
const stage = process.argv[2] ?? 'read';
const browser = await chromium.launch();
const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
const page = await context.newPage();
const problems = [];
page.on('console', (m) => m.type() === 'error' && problems.push(`console ${new URL(page.url()).pathname} ${m.text().slice(0, 160)}`));
page.on('pageerror', (e) => problems.push(`pageerror ${new URL(page.url()).pathname} ${e.message.slice(0, 160)}`));
page.on('response', (r) => r.status() >= 400 && problems.push(`${r.status()} ${r.url().split('?')[0]}`));
const settle = async () => { await page.waitForLoadState('networkidle'); await page.waitForTimeout(1200); };
const text = async () => (await page.locator('main').innerText()).replace(/\n{2,}/g, '\n').replace(/[\w.+-]+@[\w-]+\.\w+/g, '[email]');
const open = async (path) => { const r = await page.goto(base + path, { waitUntil: 'networkidle' }); await settle(); return r.status(); };
const shot = async (name, full = true) => page.screenshot({ path: `${out}/${name}.png`, fullPage: full });
const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
const notes = async () => (await page.locator('.fi-no-notification:visible').allInnerTexts()).map((t) => t.replace(/\n+/g, ' '));

await open('/login');
await page.fill('input[type=email]', 'team@greplio.com');
await page.fill('input[type=password]', env('.env').ADMIN_PASS);
await page.click('button[type=submit]');
await settle();
console.log('signed in, now at', new URL(page.url()).pathname);


for (const width of [1440, 390]) {
  await page.setViewportSize({ width, height: 900 });
  await open('/admin/ai-tasks/business_manager/business_assessment');
  const state = await text();
  console.log(width, 'task permitted:', /Permitted/.test(state), '| says blocked:', /Blocked: private data/.test(state), '| overflow', await overflow());
  await shot(`private-task-permitted-${width}`);
}
await page.setViewportSize({ width: 1440, height: 900 });
await open('/admin/business-managers');
await page.getByRole('button', { name: 'Retry assessment' }).first().click(); await settle();
console.log('assessment:', await notes());

const login = env('.env.playwright');
const customer = await (await browser.newContext({ viewport: { width: 1440, height: 900 } })).newPage();
customer.on('console', (m) => m.type() === 'error' && problems.push(`console ${m.text().slice(0, 160)}`));
customer.on('pageerror', (e) => problems.push(`pageerror ${e.message.slice(0, 160)}`));
customer.on('response', (r) => r.status() >= 400 && problems.push(`${r.status()} ${r.url().split('?')[0]}`));
const wait = async () => { await customer.waitForLoadState('networkidle'); await customer.waitForTimeout(1500); };
await customer.goto(`${base}/login`, { waitUntil: 'networkidle' });
await customer.fill('input[type=email]', login.DEV_EMAIL);
await customer.fill('input[type=password]', login.DEV_PASSWORD);
await customer.click('button[type=submit]'); await wait();
await customer.goto(`${base}/dashboard`, { waitUntil: 'networkidle' }); await wait();
const content = (await customer.locator('.fi-sidebar a[href]').evaluateAll((a) => a.map((x) => x.href))).find((h) => /content/.test(h));
await customer.goto(content, { waitUntil: 'networkidle' }); await wait();
await customer.locator('main').getByRole('button', { name: 'Write article' }).click(); await wait();
const form = customer.locator('.fi-modal-window:visible');
await form.locator('input').first().fill('How we check our work');
await form.getByRole('button', { name: /submit|write|prepare|create|confirm/i }).first().click();
await form.first().waitFor({ state: 'hidden', timeout: 180000 }).catch(() => {}); await wait();
console.log('article:', (await customer.locator('.fi-no-notification:visible').allInnerTexts()).map((t) => t.replace(/\n+/g, ' ')));
await customer.reload(); await wait();
for (const width of [1440, 390]) {
  await customer.setViewportSize({ width, height: 900 });
  await customer.waitForTimeout(800);
  console.log(width, 'draft after reload:', (await customer.locator('main').innerText()).includes('How we check our work'),
    '| overflow', await customer.evaluate(() => document.documentElement.scrollWidth - window.innerWidth));
  await customer.screenshot({ path: `${out}/private-article-draft-${width}.png`, fullPage: true });
}
console.log('problems:', problems.length ? [...new Set(problems)].slice(0, 12) : 'none');
await browser.close();
