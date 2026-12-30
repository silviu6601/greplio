// Administrator creates, tests, approves and activates an OpenAI version of the profile audit task on DEV.
import { chromium } from 'playwright';
import fs from 'node:fs';

const env = (file) => Object.fromEntries(fs.readFileSync(file, 'utf8').split('\n').filter((l) => /^[A-Z_]+=/.test(l))
  .map((l) => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1).trim().replace(/^["']|["']$/g, '')]));
const base = env('.env.playwright').DEV_BASE_URL.replace(/\/$/, '');
const out = 'docs/ai-gbp-manager/evidence/business-twin-03-3/closure/screens';
const browser = await chromium.launch();
const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, storageState: '/tmp/claude-0/s/866026666127/scratchpad/admin-state.json' });
const page = await context.newPage();
const problems = [];
page.on('pageerror', (e) => problems.push(e.message.slice(0, 160)));
page.on('response', (r) => r.status() >= 400 && problems.push(`${r.status()} ${r.url().split('?')[0]}`));
const show = async (label) => console.log(`\n--- ${label}\n` + (await page.locator('main').innerText()).replace(/\n{2,}/g, '\n').replace(/[\w.+-]+@[\w-]+\.\w+/g, '[email]').slice(Number(process.env.FROM ?? 0), Number(process.env.FROM ?? 0) + 1500));

await page.goto(`${base}/admin/ai-tasks/${process.env.TASK ?? 'profile_optimisation/profile_optimization_audit'}`, { waitUntil: 'networkidle' });
const settle = async () => { await page.waitForLoadState('networkidle'); await page.waitForTimeout(1500); };
const step = async (name) => {
  const button = page.locator('main').getByRole('button', { name, exact: true }).first();
  if (!(await button.count())) { console.log('no button', name); return false; }
  await button.click(); await settle();
  const modal = page.locator('.fi-modal-window:visible');
  if (await modal.count()) { await modal.getByRole('button', { name: /run test|confirm/i }).first().click(); }
  await modal.first().waitFor({ state: 'hidden', timeout: 180000 }).catch(() => {});
  await settle();
  return true;
};
if (process.argv[2] === 'draft') {
  await page.getByRole('button', { name: 'Change model or wording' }).click(); await settle();
  const modal = page.locator('.fi-modal-window:visible');
  const select = modal.locator('select').first();
  if (await select.count()) { await select.selectOption('openai/gpt-6-luna'); }
  else { await modal.locator('.fi-select-input-btn').first().click(); await page.getByRole('option', { name: /gpt-6-luna|GPT-6 Luna/i }).first().click(); }
  await modal.getByRole('button', { name: /submit|save|create/i }).first().click(); await settle();
}
for (const name of process.argv.slice(3)) { const ok = await step(name); console.log(name, ok); }
await show('task page');
console.log('buttons:', (await page.locator('main button').allInnerTexts()).filter(Boolean));
await page.screenshot({ path: `${out}/admin-task-after.png`, fullPage: true });
const notes = await page.locator('.fi-no-notification:visible').allInnerTexts(); console.log('notifications:', notes);
console.log('problems:', problems.length ? problems.slice(0, 8) : 'none');
await browser.close();
