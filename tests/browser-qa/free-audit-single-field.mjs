import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = path.join(ROOT, 'storage', 'app', 'greplio', 'exports', 'free-audit-single-field');
const BASE = (process.env.PLAYWRIGHT_BASE_URL || 'http://127.0.0.1:8127').replace(/\/$/, '');
const VIEWPORTS = [
  ['320', 320, 720],
  ['390', 390, 844],
  ['768', 768, 1024],
  ['1440', 1440, 1000],
];

async function main() {
  fs.mkdirSync(OUT, { recursive: true });
  const report = { pages: [], issues: [], consoleErrors: [], pageErrors: [] };
  const browser = await chromium.launch({ headless: true });

  for (const [label, width, height] of VIEWPORTS) {
    const context = await browser.newContext({ viewport: { width, height } });
    const page = await context.newPage();
    page.on('console', (message) => {
      if (message.type() === 'error') report.consoleErrors.push(message.text().slice(0, 300));
    });
    page.on('pageerror', (error) => report.pageErrors.push(String(error.message || error).slice(0, 300)));

    await page.goto(`${BASE}/free-business-analysis`, { waitUntil: 'networkidle' });
    await page.waitForTimeout(400);

    const body = await page.textContent('body');
    if (!body.includes('Get your free Google Business Profile audit.')) report.issues.push(`${label}: headline missing`);
    if (!body.includes('Get my free audit')) report.issues.push(`${label}: primary action missing`);
    if (body.includes('temporarily unavailable') || body.includes('New analyses are paused')) {
      report.issues.push(`${label}: stale paused notice present`);
    }
    const inputCount = await page.locator('input#prospect-place').count();
    if (inputCount !== 1) report.issues.push(`${label}: autocomplete input count ${inputCount}`);

    const overflow = await page.evaluate(() => Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth));
    if (overflow > 0) report.issues.push(`${label}: horizontal overflow ${overflow}px`);

    const file = path.join(OUT, `free-audit-${label}.png`);
    await page.screenshot({ path: file, fullPage: false });
    report.pages.push({ viewport: label, screenshot: path.relative(ROOT, file), overflow });

    await context.close();
  }

  await browser.close();
  fs.writeFileSync(path.join(OUT, 'report.json'), JSON.stringify(report, null, 2));
  console.log(JSON.stringify(report, null, 2));
  if (report.issues.length) process.exit(1);
}

main().catch((error) => {
  console.error(error);
  process.exit(1);
});
