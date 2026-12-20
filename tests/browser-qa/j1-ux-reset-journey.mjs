import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const BASE = process.env.PLAYWRIGHT_BASE_URL || 'http://127.0.0.1:8010';
const OUT = process.env.J1_OUT || path.join(ROOT, 'storage', 'app', 'greplio', 'exports', 'j1-ux-reset');
const VIEWPORT = process.env.J1_VIEWPORT
  ? process.env.J1_VIEWPORT.split('x').map(Number)
  : [1440, 1000];
const SKIP_ANALYSIS = process.env.J1_SKIP_ANALYSIS === '1';
const BUSINESS = {
  placeId: process.env.J1_PLACE_ID || 'ChIJgaWi-H21RIYRSO43JeIAhSY',
  name: process.env.J1_PLACE_NAME || 'Radiant Plumbing, Air Conditioning, & Electrical',
  address: process.env.J1_PLACE_ADDRESS || '901 Reinli St, Austin, TX 78751, United States',
  city: process.env.J1_PLACE_CITY || 'Austin',
};

fs.mkdirSync(OUT, { recursive: true });

const browser = await chromium.launch();
const context = await browser.newContext({ viewport: { width: VIEWPORT[0], height: VIEWPORT[1] }, locale: 'en-US' });
const page = await context.newPage();
const errors = [];

page.on('console', (msg) => {
  if (msg.type() === 'error') {
    errors.push(msg.text());
  }
});

await page.goto(`${BASE}/free-business-analysis`, { waitUntil: 'domcontentloaded' });
await page.waitForFunction(() => typeof window.Livewire !== 'undefined');
await page.screenshot({ path: path.join(OUT, '01-step1-desktop.png'), fullPage: false });

await page.evaluate(async (business) => {
  const component = window.Livewire.all().find((candidate) => candidate.name === 'public-prospect-analysis');
  if (!component) {
    throw new Error('public-prospect-analysis component not found');
  }
  component.$wire.set('placeId', business.placeId);
  component.$wire.set('placeName', business.name);
  component.$wire.set('placeAddress', business.address);
  component.$wire.set('placeCity', business.city);
  return true;
}, BUSINESS);

await page.getByRole('button', { name: 'Get my free audit' }).click();
await page.getByText('Review search focus', { exact: true }).waitFor({ timeout: 20000 });
await page.screenshot({ path: path.join(OUT, '02-step2-discovering.png'), fullPage: false });

await page.getByText('Recommended searches', { exact: true }).waitFor({ timeout: 120000 });
await page.screenshot({ path: path.join(OUT, '03-step2-ready.png'), fullPage: true });

const focusText = await page.locator('body').innerText();
fs.writeFileSync(path.join(OUT, 'step2-text.txt'), focusText);

if (SKIP_ANALYSIS) {
  fs.writeFileSync(
    path.join(OUT, 'summary.json'),
    JSON.stringify({ business: BUSINESS, consoleErrors: errors, url: page.url(), viewport: VIEWPORT, stopped: 'after-search-focus' }, null, 2),
  );
  await browser.close();
  process.exit(0);
}

await page.getByRole('button', { name: 'Analyze my business' }).click();
await page.getByText('Your analysis is running', { exact: false }).waitFor({ timeout: 20000 });
await page.screenshot({ path: path.join(OUT, '04-step3-running.png'), fullPage: false });

await page.getByRole('button', { name: 'View my growth report' }).waitFor({ timeout: 600000 });
await page.screenshot({ path: path.join(OUT, '05-step3-complete.png'), fullPage: false });

fs.writeFileSync(
  path.join(OUT, 'summary.json'),
  JSON.stringify({ business: BUSINESS, consoleErrors: errors, url: page.url() }, null, 2),
);

await browser.close();
