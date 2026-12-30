// Signed-in DEV check of AI-ROUTING-01. It never approves or activates a version: that is the owner's act.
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

const task = '/admin/ai-tasks/review_replies/review_reply_generation';
const modal = () => page.locator('.fi-modal-window:visible');
const draft = async (choice, addition) => {
  await page.getByRole('button', { name: 'Change model or wording' }).click(); await settle();
  const select = modal().locator('select').first();
  if (await select.count()) { await select.selectOption(choice); }
  else { await modal().locator('.fi-select-input-btn').first().click(); await page.getByRole('option', { name: choice.replace('/', ' / '), exact: true }).first().click(); }
  if (addition) { const box = modal().locator('textarea').first(); await box.fill(`${await box.inputValue()} ${addition}`); }
  await modal().getByRole('button', { name: 'Save draft' }).click(); await settle();
  console.log('saved:', await notes());
};
const newestDraft = () => page.locator('main li', { hasText: '· draft ·' }).first();

if (stage === 'read') {
  for (const width of [1440, 390]) {
    await page.setViewportSize({ width, height: 900 });
    for (const [path, name] of [['/admin/ai-tasks', 'ai-tasks'], ['/admin/ai-providers', 'ai-providers'], ['/admin/ai-history', 'ai-history'], ['/admin/ai-brain', 'ai-brain'], [task, 'task-review-reply'], ['/admin/ai-tasks/business_manager/business_assessment', 'task-blocked-assessment']]) {
      const status = await open(path);
      console.log(`\n=== ${width} ${path} ${status} overflow=${await overflow()}`);
      const body = await text();
      if (width === 1440) console.log(body.slice(0, path.includes('task-') || path.includes('ai-tasks/') ? 1900 : 700));
      if (path === '/admin/ai-tasks') console.log('openai rows:', (body.match(/openai \//g) ?? []).length, '| deepseek-flash rows:', (body.match(/deepseek \/ deepseek-flash/g) ?? []).length);
      await shot(`${name}-${width}`, path !== '/admin/ai-history');
    }
  }
}

if (stage === 'alternative') {
  await open(task);
  await draft('openai/gpt-6-luna');
  await newestDraft().getByRole('button', { name: 'Preview' }).click(); await settle();
  const body = await text();
  console.log('preview says not permitted:', body.includes('Not permitted without the owner'), '| still runs on standard:', /deepseek \/ deepseek-flash · standard/.test(body));
  await shot('alternative-preview-1440');
  await newestDraft().getByRole('button', { name: 'Test' }).click(); await settle();
  await modal().getByRole('button', { name: 'Run test' }).click(); await settle();
  console.log('test of unapproved model:', await notes());
  await shot('alternative-test-refused-1440', false);
  console.log('approve button on untested draft:', await newestDraft().getByRole('button', { name: 'Approve', exact: true }).count(), '| activate:', await newestDraft().getByRole('button', { name: 'Activate' }).count());
}

if (stage === 'wording') {
  await open(task);
  await draft('deepseek/deepseek-flash', 'Keep the reply to at most three sentences.');
  await newestDraft().getByRole('button', { name: 'Test' }).click(); await settle();
  await modal().getByRole('button', { name: 'Run test' }).click();
  await modal().first().waitFor({ state: 'hidden', timeout: 240000 }).catch(() => {}); await settle();
  console.log('test:', await notes());
  await newestDraft().getByText('Compare results').click(); await settle();
  console.log((await newestDraft().innerText()).slice(0, 2500));
  console.log('owner can approve (not clicked):', await newestDraft().getByRole('button', { name: 'Approve', exact: true }).count());
  await shot('wording-test-1440');
  await page.reload(); await settle();
  console.log('draft persisted after reload:', await newestDraft().count());
}

if (stage === 'research') {
  await open('/admin/ai-brain/review_replies');
  console.log((await text()).slice(0, 500));
  await page.locator('main').getByRole('button', { name: /run research/i }).first().click(); await settle();
  if (await modal().count()) { await modal().getByRole('button', { name: /confirm|run/i }).first().click(); await settle(); }
  console.log('research:', await notes());
}

console.log('\nproblems:', problems.length ? [...new Set(problems)].slice(0, 12) : 'none');
await browser.close();
