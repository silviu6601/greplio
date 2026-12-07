import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const HTML_PATH = process.env.REPORT_HTML_PATH;
const OUT = process.env.REPORT_SCREENSHOT_OUT || path.join(ROOT, 'storage', 'app', 'greplio', 'exports', 'report-screenshots');
const VIEWPORTS = [
  ['320', 320, 720],
  ['390', 390, 844],
  ['768', 768, 1024],
  ['1440', 1440, 1000],
];

if (!HTML_PATH) {
  console.error('REPORT_HTML_PATH is required.');
  process.exit(2);
}

const htmlPath = path.resolve(HTML_PATH);
if (!fs.existsSync(htmlPath)) {
  console.error(`Report HTML not found: ${htmlPath}`);
  process.exit(2);
}

fs.mkdirSync(OUT, { recursive: true });

async function main() {
  const browser = await chromium.launch({ headless: true });
  const issues = [];
  const pages = [];
  const fileUrl = `file://${htmlPath}`;

  for (const [label, width, height] of VIEWPORTS) {
    const context = await browser.newContext({ viewport: { width, height } });
    await context.tracing.start({ screenshots: false, snapshots: false });
    const page = await context.newPage();
    page.on('console', (message) => {
      if (message.type() === 'error') issues.push(`${label}: console ${message.text().slice(0, 300)}`);
    });
    page.on('pageerror', (error) => issues.push(`${label}: page ${String(error.message || error).slice(0, 300)}`));

    await page.goto(fileUrl, { waitUntil: 'load', timeout: 30000 });
    const overflow = await page.evaluate(() => Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth));
    if (overflow > 0) issues.push(`${label}: horizontal overflow ${overflow}px`);

    const screenshot = path.join(OUT, `report-${label}.png`);
    await page.screenshot({ path: screenshot, fullPage: true });
    pages.push({ viewport: label, screenshot: path.relative(ROOT, screenshot), overflow });
    const trace = path.join(OUT, `report-${label}-trace.zip`);
    await context.tracing.stop({ path: trace });
    pages[pages.length - 1].trace = path.relative(ROOT, trace);
    await context.close();
  }

  await browser.close();
  const result = { htmlPath, issues, pages };
  fs.writeFileSync(path.join(OUT, 'report.json'), JSON.stringify(result, null, 2));
  console.log(JSON.stringify(result, null, 2));
  process.exit(issues.length ? 1 : 0);
}

main().catch((error) => {
  console.error(error);
  process.exit(1);
});
