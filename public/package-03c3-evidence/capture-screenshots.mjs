import { chromium } from 'playwright';
import fs from 'node:fs';
import path from 'node:path';

const root = process.cwd();
const sourceDir = path.join(root, 'public/package-03c3-evidence/standalone-html');
const outDir = path.join(root, 'public/package-03c3-evidence/screenshots');
fs.mkdirSync(outDir, { recursive: true });

const files = fs.readdirSync(sourceDir).filter((name) => name.endsWith('.html')).sort();
const browser = await chromium.launch({ headless: true });

for (const file of files) {
  const label = file.replace(/\.html$/, '');
  const url = 'file://' + path.join(sourceDir, file);

  const page = await browser.newPage({ viewport: { width: 1440, height: 1000 }, deviceScaleFactor: 1 });
  await page.goto(url, { waitUntil: 'load', timeout: 60000 });
  await page.waitForTimeout(1500);
  await page.screenshot({ path: path.join(outDir, `${label}-desktop-full.png`), fullPage: true });
  const section = page.locator('[data-section="competitors"]');
  if (await section.count() > 0) {
    await section.screenshot({ path: path.join(outDir, `${label}-competitor-intelligence.png`) });
  }
  await page.close();

  const mobile = await browser.newPage({ viewport: { width: 390, height: 844 }, deviceScaleFactor: 1 });
  await mobile.goto(url, { waitUntil: 'load', timeout: 60000 });
  await mobile.waitForTimeout(1000);
  await mobile.screenshot({ path: path.join(outDir, `${label}-mobile-full.png`), fullPage: true });
  await mobile.close();

  console.log(`captured ${label}`);
}

await browser.close();
