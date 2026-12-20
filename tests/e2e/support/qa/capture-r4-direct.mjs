import { chromium } from '@playwright/test';
import dotenv from 'dotenv';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { sanitizeHtml, sanitizeText } from './sanitize-evidence.mjs';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const projectRoot = path.resolve(__dirname, '..', '..', '..', '..');
dotenv.config({ path: path.join(projectRoot, '.env') });

const evidenceDir = path.join(projectRoot, process.env.QA_EVIDENCE_DIR || 'docs/ai-gbp-manager/evidence/r4/2026-12-20-0df1e0da');
const screenshots = path.join(evidenceDir, 'screenshots');
const htmlDir = path.join(evidenceDir, 'html');
fs.mkdirSync(screenshots, { recursive: true });
fs.mkdirSync(htmlDir, { recursive: true });

const browser = await chromium.launch({ headless: true });
const context = await browser.newContext({
  baseURL: process.env.PLAYWRIGHT_BASE_URL || 'https://dev.greplio.com',
  viewport: { width: 1440, height: 1000 },
});
const page = await context.newPage();

await page.goto('/login');
await page.locator('input[name="email"]').fill(process.env.PLAYWRIGHT_EMAIL);
await page.locator('input[name="password"]').fill(process.env.PLAYWRIGHT_PASSWORD);
await page.locator('button[type="submit"]').first().click();
await page.waitForURL(/\/dashboard\//, { timeout: 45000 });

const pages = [
  ['reviews', 'review-center', 'review-center'],
  ['review-growth', 'review-growth', 'review-growth'],
  ['content', 'content-manager', 'content-manager'],
  ['guard', 'profile-guard', 'profile-guard'],
  ['weekly', 'weekly-summary', 'weekly-summary'],
];
const results = [];

for (const [slug, shotName, htmlName] of pages) {
  try {
    await page.goto(`/dashboard/2411b9d8-ec49-11f1-99f0-920008085082/locations/76/${slug}`, { waitUntil: 'domcontentloaded', timeout: 30000 });
    await page.waitForTimeout(1500);
    const shot = path.join(screenshots, `${shotName}-desktop-1440.jpg`);
    await page.screenshot({ path: shot, fullPage: true });
    fs.writeFileSync(path.join(htmlDir, `${htmlName}-desktop-1440.html`), sanitizeHtml(await page.content()));
    results.push({ page: slug, ok: true, url: page.url() });
  } catch (error) {
    results.push({ page: slug, ok: false, error: String(error).slice(0, 300) });
  }
}

fs.writeFileSync(path.join(evidenceDir, 'r4-direct-navigation.json'), sanitizeText(JSON.stringify({
  classification: 'REAL AUTHENTICATED DEV',
  note: 'Direct location page URLs after authenticated login; menu navigation was not re-exercised for these pages in this capture.',
  results,
}, null, 2)));

await browser.close();
console.log(JSON.stringify(results, null, 2));
