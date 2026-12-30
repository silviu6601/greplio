// Signed-in DEV check of the customer dashboard while private-data AI tasks are blocked. Starts no paid collection.
import { chromium } from 'playwright';
import fs from 'node:fs';

const env = (file) => Object.fromEntries(fs.readFileSync(file, 'utf8').split('\n').filter((l) => /^[A-Z_]+=/.test(l))
  .map((l) => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1).trim().replace(/^["']|["']$/g, '')]));
const login = env('.env.playwright');
const base = login.DEV_BASE_URL.replace(/\/$/, '');
const out = 'docs/ai-gbp-manager/evidence/ai-routing-01/screens';
const browser = await chromium.launch();
const page = await (await browser.newContext({ viewport: { width: 1440, height: 900 } })).newPage();
const problems = [];
page.on('console', (m) => m.type() === 'error' && problems.push(`console ${m.text().slice(0, 160)}`));
page.on('pageerror', (e) => problems.push(`pageerror ${e.message.slice(0, 160)}`));
page.on('response', (r) => r.status() >= 400 && problems.push(`${r.status()} ${r.url().split('?')[0]}`));
const settle = async () => { await page.waitForLoadState('networkidle'); await page.waitForTimeout(1200); };

await page.goto(`${base}/login`, { waitUntil: 'networkidle' });
await page.fill('input[type=email]', login.DEV_EMAIL);
await page.fill('input[type=password]', login.DEV_PASSWORD);
await page.click('button[type=submit]');
await settle();
await page.goto(`${base}/dashboard`, { waitUntil: 'networkidle' });
await settle();
const links = [...new Set(await page.locator('.fi-sidebar a[href]').evaluateAll((a) => a.map((x) => x.href)))].filter((h) => h.includes('/dashboard/'));
console.log('sidebar pages:', links.length);
for (const width of [1440, 390]) {
  await page.setViewportSize({ width, height: 900 });
  for (const href of links) {
    const response = await page.goto(href, { waitUntil: 'networkidle' });
    await settle();
    const path = new URL(href).pathname.split('/').slice(3).join('/') || 'home';
    const body = await page.locator('main').innerText();
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    const leak = body.match(/deepseek|openai|processor_not_eligible|private data/i)?.[0] ?? 'none';
    console.log(width, path, response.status(), 'overflow', overflow, 'internal wording', leak);
    if (/content|review|profile|weekly|home|growth|opportunit/.test(path)) await page.screenshot({ path: `${out}/dash-${path.replace(/[^a-z0-9]+/gi, '-')}-${width}.png`, fullPage: true });
  }
}
await page.setViewportSize({ width: 1440, height: 900 });
const content = links.find((h) => /content/.test(h));
if (content) {
  await page.goto(content, { waitUntil: 'networkidle' });
  await settle();
  await page.locator('main').getByRole('button', { name: 'Write article' }).click();
  await settle();
  const modal = page.locator('.fi-modal-window:visible');
  await modal.locator('input').first().fill('How we check our work');
  await modal.getByRole('button', { name: /submit|write|prepare|create|confirm/i }).first().click();
  await settle();
  console.log('notification:', (await page.locator('.fi-no-notification:visible').allInnerTexts()).map((t) => t.replace(/\n+/g, ' ')));
  console.log('form keeps the topic:', await modal.count() ? await modal.locator('input').first().inputValue() : 'closed');
  await page.screenshot({ path: `${out}/dash-blocked-draft-1440.png` });
  await page.reload(); await settle();
  console.log('nothing saved after reload:', (await page.locator('main').innerText()).includes('Nothing is here yet'));
}
console.log('problems:', problems.length ? [...new Set(problems)].slice(0, 12) : 'none');
await browser.close();
