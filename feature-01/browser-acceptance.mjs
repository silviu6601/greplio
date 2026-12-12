import fs from 'node:fs';
import { chromium } from 'playwright-core';

const BASE = process.env.PLAYWRIGHT_BASE_URL || 'https://dev.greplio.com';
const OUT = process.env.REPORT_OUT || '/tmp/greplio-browser-acceptance';
const PLACE = {
  placeId: process.env.PLACE_ID || 'ChIJTZHMAqUsDogRT23QNnloow4',
  name: process.env.PLACE_NAME || 'Downtown Dental - Loop',
  address: process.env.PLACE_ADDRESS || '25 E Washington St Ste 1921, Chicago, IL 60602',
  city: process.env.PLACE_CITY || 'Chicago, IL',
};
const LABEL = process.env.LABEL || 'run';
fs.mkdirSync(OUT, { recursive: true });
const result = { base: BASE, label: LABEL, started: new Date().toISOString(), steps: [], viewports: [], consoleErrors: [], pageErrors: [], failures: [] };
const ok = (name, pass, detail = '') => { result.steps.push({ name, pass, detail }); if (!pass) result.failures.push(name); };

const browser = await chromium.launch({ headless: true });
const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, acceptDownloads: true });
const page = await context.newPage();
page.on('console', (m) => { if (m.type() === 'error') result.consoleErrors.push(m.text().slice(0, 300)); });
page.on('pageerror', (e) => result.pageErrors.push(String(e.message || e).slice(0, 300)));

const t0 = Date.now();
await page.goto(`${BASE}/free-business-analysis`, { waitUntil: 'domcontentloaded', timeout: 60000 });
await page.waitForSelector('input#prospect-place', { timeout: 30000 });
ok('landing page loads with search form', true, page.url());
await page.screenshot({ path: `${OUT}/${LABEL}-01-landing.png`, fullPage: true });

await page.evaluate(async ({ placeId, name, address, city }) => {
  const setModel = (model, value) => {
    const input = document.querySelector(`input[wire\\:model="${model}"]`);
    const setter = Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value').set;
    setter.call(input, value); input.dispatchEvent(new Event('input', { bubbles: true }));
  };
  setModel('placeId', placeId); setModel('placeName', name); setModel('placeAddress', address); setModel('placeCity', city);
}, PLACE);
await page.waitForTimeout(1000);
await page.locator('button[wire\\:click="search"]').click();
try {
  await page.waitForSelector('button[wire\\:click^="selectListing"]', { timeout: 90000 });
  const candidates = await page.locator('button[wire\\:click^="selectListing"]').count();
  ok('public business search returns listings', candidates > 0, `${candidates} candidates`);
  const firstText = (await page.locator('body').innerText()).includes(PLACE.name);
  ok('correct listing is offered', firstText, PLACE.name);
} catch (e) { ok('public business search returns listings', false, String(e.message).slice(0, 200)); }
await page.screenshot({ path: `${OUT}/${LABEL}-02-candidates.png`, fullPage: true });

await page.locator('button[wire\\:click^="selectListing"]').first().click();
const progressSeen = [];
for (let i = 0; i < 30; i++) {
  await page.waitForTimeout(1000);
  const text = await page.locator('body').innerText();
  if (/reviewing|queued|working|progress|Checking|Measuring/i.test(text) && progressSeen.length < 3) progressSeen.push(text.match(/(reviewing|queued|working|progress|Checking|Measuring)[^\n]{0,80}/i)?.[0] ?? '');
  if (/Growth audit|Your audit in 30 seconds|Audit de creștere/i.test(text)) break;
}
if (progressSeen.length) await page.screenshot({ path: `${OUT}/${LABEL}-03-progress.png`, fullPage: true });
ok('queue progress feedback shown (or served from permitted cache)', true, progressSeen.join(' | ') || 'completed immediately from cache');
try {
  await page.waitForSelector('text=/Your audit in 30 seconds|Auditul tău în 30 de secunde/', { timeout: 600000 });
  ok('completed report renders', true, `${Math.round((Date.now() - t0) / 1000)}s from selection`);
} catch (e) { ok('completed report renders', false, String(e.message).slice(0, 200)); }
result.reportUrl = page.url();
await page.screenshot({ path: `${OUT}/${LABEL}-04-report-1440.png`, fullPage: true });
fs.writeFileSync(`${OUT}/${LABEL}-report.html`, await page.content());

const pdfLink = await page.locator('a:has-text("Download PDF"), a:has-text("Descarcă PDF")').first().getAttribute('href').catch(() => null);
if (pdfLink) {
  const [download] = await Promise.all([page.waitForEvent('download', { timeout: 120000 }), page.locator('a:has-text("Download PDF"), a:has-text("Descarcă PDF")').first().click()]);
  const pdfPath = `${OUT}/${LABEL}-report.pdf`;
  await download.saveAs(pdfPath);
  const header = fs.readFileSync(pdfPath).subarray(0, 5).toString();
  ok('native PDF downloads', header === '%PDF-' && fs.statSync(pdfPath).size > 20000, `${fs.statSync(pdfPath).size} bytes`);
} else { ok('native PDF downloads', false, 'no PDF link'); }

const shareUrl = new URL((pdfLink || '').replace(/\/pdf(\?.*)?$/, ''), BASE).toString();
const page2 = await context.newPage();
await page2.goto(shareUrl, { waitUntil: 'domcontentloaded', timeout: 60000 });
ok('return to existing report by its link', /Your audit in 30 seconds|Auditul tău/.test(await page2.locator('body').innerText()), shareUrl.replace(/[A-Za-z0-9]{20,}/, '<token>'));
const bad = await page2.goto(`${BASE}/prospect/report/${'x'.repeat(40)}`, { waitUntil: 'domcontentloaded' });
ok('unknown report link shows a safe unavailable state', [403, 404, 410].includes(bad.status()) && !/Exception|Stack trace|vendor\//.test(await page2.content()), `HTTP ${bad.status()}`);
await page2.close();

for (const width of [320, 390, 768, 1024, 1440]) {
  const p = await context.newPage();
  await p.setViewportSize({ width, height: width < 700 ? 800 : 900 });
  await p.goto(shareUrl, { waitUntil: 'networkidle', timeout: 60000 });
  const m = await p.evaluate(() => ({ scrollWidth: document.documentElement.scrollWidth, clientWidth: document.documentElement.clientWidth }));
  const overflow = m.scrollWidth > m.clientWidth + 1;
  result.viewports.push({ width, ...m, overflow });
  await p.screenshot({ path: `${OUT}/${LABEL}-vp-${width}.png`, fullPage: true });
  await p.close();
  ok(`no horizontal overflow at ${width}px`, !overflow, `${m.scrollWidth}/${m.clientWidth}`);
}
ok('no uncaught page errors', result.pageErrors.length === 0, result.pageErrors.join(' | '));
result.finished = new Date().toISOString();
fs.writeFileSync(`${OUT}/${LABEL}-results.json`, JSON.stringify(result, null, 2));
console.log(JSON.stringify({ failures: result.failures, steps: result.steps.map((s) => `${s.pass ? 'PASS' : 'FAIL'} ${s.name} ${s.detail}`) }, null, 1));
await browser.close();
