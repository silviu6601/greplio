import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = path.join(ROOT, 'storage', 'app', 'greplio', 'exports', 'free-audit-connected');
const BASE = (process.env.PLAYWRIGHT_BASE_URL || 'https://dev.greplio.com').replace(/\/$/, '');

async function main() {
  fs.mkdirSync(OUT, { recursive: true });
  const report = { base: BASE, issues: [], consoleErrors: [], pageErrors: [] };
  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  const page = await context.newPage();
  page.on('console', (message) => {
    if (message.type() === 'error') report.consoleErrors.push(message.text().slice(0, 300));
  });
  page.on('pageerror', (error) => report.pageErrors.push(String(error.message || error).slice(0, 300)));

  await page.goto(`${BASE}/free-business-analysis`, { waitUntil: 'networkidle', timeout: 60000 });
  const connectButton = page.getByRole('button', { name: /Connect Google Business Profile/i });
  if (await connectButton.count() !== 1) report.issues.push('connect button missing');
  const formAction = await page.locator('form[action*="google/connect"]').getAttribute('action').catch(() => null);
  if (!formAction) report.issues.push('connect form action missing');
  await page.screenshot({ path: path.join(OUT, 'free-audit-connected.png'), fullPage: false });

  await browser.close();
  fs.writeFileSync(path.join(OUT, 'report.json'), JSON.stringify({ ...report, formAction }, null, 2));
  console.log(JSON.stringify({ ...report, formAction }, null, 2));
  process.exit(report.issues.length ? 1 : 0);
}

main().catch((error) => {
  console.error(error);
  process.exit(1);
});
