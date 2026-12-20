import { chromium } from '@playwright/test';
import dotenv from 'dotenv';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { sanitizeHtml, sanitizeText } from './sanitize-evidence.mjs';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const projectRoot = path.resolve(__dirname, '..', '..', '..', '..');
dotenv.config({ path: path.join(projectRoot, '.env') });

const evidenceDir = path.join(
  projectRoot,
  process.env.QA_EVIDENCE_DIR || 'docs/ai-gbp-manager/evidence/r4/2026-12-20-0df1e0da',
);
const screenshots = path.join(evidenceDir, 'screenshots');
const htmlDir = path.join(evidenceDir, 'html');
fs.mkdirSync(screenshots, { recursive: true });
fs.mkdirSync(htmlDir, { recursive: true });

const browser = await chromium.launch({ headless: true });
const artifacts = [];

function track(name) {
  artifacts.push(path.relative(projectRoot, name));
}

async function settle(page, timeout = 5000) {
  await page.waitForLoadState('domcontentloaded').catch(() => {});
  await page
    .waitForFunction(
      () => document.readyState === 'complete' && !document.querySelector('[x-cloak]'),
      { timeout },
    )
    .catch(() => {});
  await page.waitForTimeout(300);
}

async function shot(page, name, fullPage = true) {
  const file = path.join(screenshots, name);
  await settle(page);
  await page.screenshot({ path: file, fullPage });
  track(file);
  return file;
}

async function html(page, name) {
  const file = path.join(htmlDir, name);
  fs.writeFileSync(file, sanitizeHtml(await page.content()));
  track(file);
  return file;
}

async function text(name, content) {
  const file = path.join(evidenceDir, name);
  fs.writeFileSync(file, sanitizeText(JSON.stringify(content, null, 2)));
  track(file);
  return file;
}

async function login(page) {
  await page.goto('/login');
  await page.locator('input[name="email"]').fill(process.env.PLAYWRIGHT_EMAIL);
  await page.locator('input[name="password"]').fill(process.env.PLAYWRIGHT_PASSWORD);
  await page.locator('button[type="submit"]').first().click();
  await page.waitForURL(/\/dashboard\//, { timeout: 45000 });
  await settle(page);
}

async function navigateTo(page, locationName, itemName) {
  const manage = page.getByRole('button', { name: 'Manage location' }).first();
  await manage.scrollIntoViewIfNeeded().catch(() => {});
  await manage.click();
  await page.getByRole('menuitem', { name: itemName }).waitFor({ timeout: 10000 });
  await page.getByRole('menuitem', { name: itemName }).click();
  await settle(page);
}

async function capture() {
  for (const [name, viewport] of [
    ['desktop-1440', { width: 1440, height: 1000 }],
    ['mobile-390', { width: 390, height: 844, isMobile: true, hasTouch: true }],
  ]) {
    const context = await browser.newContext({
      baseURL: process.env.PLAYWRIGHT_BASE_URL || 'https://dev.greplio.com',
      viewport: { width: viewport.width, height: viewport.height },
      ...(viewport.isMobile ? { isMobile: true, hasTouch: true } : {}),
    });
    const page = await context.newPage();
    const consoleErrors = [];
    page.on('console', (message) => {
      if (message.type() === 'error') {
        consoleErrors.push(message.text());
      }
    });

    await login(page);
    await shot(page, `01-dev-dashboard-${name}.jpg`);
    await html(page, `dev-dashboard-${name}.html`);

    const journeys = [
      ['Profile growth plan', '02-dev-profile', 'dev-profile'],
      ['Review center', '03-review-center', 'review-center'],
      ['Review growth', '04-review-growth', 'review-growth'],
      ['Content manager', '05-content-manager', 'content-manager'],
      ['Profile Guard', '06-profile-guard', 'profile-guard'],
      ['Weekly summary', '07-weekly-summary', 'weekly-summary'],
    ];
    const results = {};

    for (const [itemName, shotName, htmlName] of journeys) {
      try {
        await navigateTo(page, 'NeoQRcode', itemName);
        await shot(page, `${shotName}-${name}.jpg`);
        await html(page, `${htmlName}-${name}.html`);
        results[itemName] = { ok: true, url: page.url() };
      } catch (error) {
        results[itemName] = { ok: false, error: String(error).slice(0, 300) };
      }
    }

    await text(`r4-dev-navigation-${name}.json`, {
      businessName: 'NeoQRcode',
      classification: 'REAL AUTHENTICATED DEV',
      journeys: results,
      consoleErrors,
    });
    await context.close();
  }
}

await capture();
await browser.close();

fs.writeFileSync(
  path.join(evidenceDir, 'browser-artifacts.json'),
  JSON.stringify({ artifacts }, null, 2),
);
console.log(JSON.stringify({ evidenceDir: path.relative(projectRoot, evidenceDir), artifactCount: artifacts.length }, null, 2));
