import { chromium } from 'playwright';
import fs from 'node:fs';

const query = process.argv[2] || 'Cabinet stomatologic Iasi';
const expectName = process.argv[3] || null;
const viewports = [320, 390, 768, 1440];
const out = 'public/build/public-journey';
fs.mkdirSync(out, { recursive: true });

const browser = await chromium.launch({ headless: true });
const context = await browser.newContext({ acceptDownloads: true, viewport: { width: 390, height: 844 } });
const page = await context.newPage();

async function traceStart(name) {
  await context.tracing.start({ screenshots: true, snapshots: true });
}

async function traceStop(name) {
  await context.tracing.stop({ path: `${out}/${name}-trace.zip` });
}

await traceStart('journey');
await page.goto('https://dev.greplio.com/free-business-analysis', { waitUntil: 'networkidle', timeout: 45000 });
await page.fill('#prospect-place', query);
await page.waitForSelector('.pac-container .pac-item', { timeout: 15000 });
const first = page.locator('.pac-container .pac-item').first();
const firstText = (await first.textContent()) || '';
await first.click();

const selectedName = expectName || firstText.split(',')[0].trim();
const searchButton = page.getByRole('button', { name: 'Get my free audit' });
await page.waitForFunction(() => {
  const el = [...document.querySelectorAll('button')].find(b => b.textContent.includes('Get my free audit'));
  return el && !el.disabled;
}, null, { timeout: 15000 });
await searchButton.click();
await page.waitForSelector('text=Generate my audit', { timeout: 30000 });
await page.getByRole('button', { name: 'Generate my audit' }).first().click();

await page.waitForSelector('text=Profile readiness', { timeout: 180000 });
await page.waitForFunction(() => !document.body.innerText.includes('Your audit is in progress'), null, { timeout: 180000 }).catch(() => {});

for (const w of viewports) {
  await page.setViewportSize({ width: w, height: 900 });
  await page.waitForTimeout(400);
  await page.screenshot({ path: `${out}/report-${w}.png`, fullPage: true });
}

const pdfLink = page.getByRole('link', { name: 'Download PDF' }).first();
let pdfPath = null;
if (await pdfLink.count()) {
  const downloadPromise = page.waitForEvent('download', { timeout: 60000 });
  await pdfLink.click();
  const download = await downloadPromise;
  pdfPath = `${out}/report.pdf`;
  await download.saveAs(pdfPath);
}

if (pdfPath) {
  const buf = fs.readFileSync(pdfPath);
  if (buf.length < 100 || buf.subarray(0, 5).toString() !== '%PDF-') {
    throw new Error('Downloaded PDF is invalid.');
  }
}

await traceStop('journey');
console.log(JSON.stringify({ query, selectedName, pdf: pdfPath, screenshots: viewports.map(w => `${out}/report-${w}.png`) }));
await browser.close();
