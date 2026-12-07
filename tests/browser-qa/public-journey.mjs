import { chromium } from 'playwright';
import fs from 'node:fs';

const viewports = [320, 390, 768, 1440];
const out = 'public/build/public-journey';
fs.mkdirSync(out, { recursive: true });

const browser = await chromium.launch({ headless: true });
const context = await browser.newContext({ acceptDownloads: true, viewport: { width: 390, height: 844 } });
const page = await context.newPage();

await page.goto('https://dev.greplio.com/free-business-analysis', { waitUntil: 'networkidle', timeout: 45000 });
await page.fill('#prospect-place', 'Cabinet stomatologic Iasi');
await page.waitForTimeout(2200);
await page.locator('.pac-item').first().click();
await page.waitForTimeout(800);
await page.getByRole('button', { name: 'Get my free audit' }).click();
await page.waitForTimeout(3000);
const generate = page.getByRole('button', { name: 'Generate my audit' }).first();
if (await generate.count()) {
  await generate.click();
  await page.waitForTimeout(5000);
}
await page.waitForSelector('text=Profile readiness', { timeout: 120000 }).catch(() => {});
for (const w of viewports) {
  await page.setViewportSize({ width: w, height: 900 });
  await page.waitForTimeout(800);
  await page.screenshot({ path: `${out}/report-${w}.png`, fullPage: true });
}
const download = await Promise.race([
  page.waitForEvent('download', { timeout: 15000 }).then(async d => { await d.saveAs(`${out}/report.pdf`); return true; }).catch(() => false),
  (async () => { const link = page.getByRole('link', { name: 'Download PDF' }).first(); if (await link.count()) { await link.click(); return true; } return false; })(),
]);
console.log('DOWNLOAD', download ? 'ok' : 'none');
console.log('TITLE', await page.title());
await browser.close();
