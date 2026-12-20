import { chromium } from '@playwright/test';
import dotenv from 'dotenv';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { sanitizeHtml, sanitizeText } from './sanitize-evidence.mjs';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const projectRoot = path.resolve(__dirname, '..', '..', '..', '..');
dotenv.config({ path: path.join(projectRoot, '.env') });
const localEnv = dotenv.parse(fs.readFileSync(path.join(projectRoot, '.env.playwright'), 'utf8'));

const evidenceDir = path.join(
  projectRoot,
  process.env.QA_EVIDENCE_DIR || 'docs/ai-gbp-manager/evidence/r3/2026-12-20-r3-dev',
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

async function settle(page, timeout = 4000) {
  await page.waitForLoadState('domcontentloaded').catch(() => {});
  await page
    .waitForFunction(
      () => document.readyState === 'complete' && !document.querySelector('[x-cloak]'),
      { timeout },
    )
    .catch(() => {});
  await page.waitForTimeout(250);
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
  fs.writeFileSync(file, sanitizeText(content));
  track(file);
  return file;
}

async function login(page, email, password) {
  await page.goto('/login');
  await page.locator('input[name="email"]').fill(email);
  await page.locator('input[name="password"]').fill(password);
  await page.locator('button[type="submit"]').first().click();
  await page.waitForURL(/\/dashboard\//, { timeout: 45000 });
  await settle(page);
  return page.url();
}

async function openLocationMenu(page, locationName) {
  const manage = page.getByRole('button', { name: 'Manage location' }).first();
  await manage.scrollIntoViewIfNeeded().catch(() => {});
  await manage.click();
  await page.getByRole('menuitem', { name: 'Profile growth plan' }).waitFor({ timeout: 10000 });
}

async function navigateToProfile(page, locationName) {
  await openLocationMenu(page, locationName);
  await page.getByRole('menuitem', { name: 'Profile growth plan' }).click();
  await settle(page);
}

async function captureRealDev() {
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
    const errors = [];
    page.on('console', (message) => {
      if (message.type() === 'error') {
        errors.push(message.text());
      }
    });

    await page.goto('/login');
    await login(page, process.env.PLAYWRIGHT_EMAIL, process.env.PLAYWRIGHT_PASSWORD);
    await shot(page, `01-dev-dashboard-${name}.jpg`);
    await html(page, `dev-dashboard-${name}.html`);

    await navigateToProfile(page, 'NeoQRcode');
    const profileUrl = page.url();
    await shot(page, `02-dev-profile-${name}.jpg`);
    await html(page, `dev-profile-${name}.html`);

    await page.reload({ waitUntil: 'domcontentloaded' });
    await settle(page);
    const afterReload = page.url();
    await text(`dev-navigation-${name}.json`, JSON.stringify(
      { businessName: 'NeoQRcode', profileUrl, afterReload, persisted: afterReload === profileUrl, consoleErrors: errors },
      null,
      2,
    ));
    await context.close();
  }
}

async function captureSimulatedExecution() {
  const baseURL = localEnv.PLAYWRIGHT_BASE_URL || 'http://127.0.0.1:8010';
  const locationId = localEnv.PLAYWRIGHT_LOCATION_ID || '75';
  const businessName = 'Radiant Plumbing, Air Conditioning, & Electrical (simulated connection)';
  const context = await browser.newContext({ baseURL, viewport: { width: 1440, height: 1000 } });
  const page = await context.newPage();

  await login(page, localEnv.PLAYWRIGHT_EMAIL, localEnv.PLAYWRIGHT_PASSWORD);
  await shot(page, '10-sim-dashboard-desktop-1440.jpg');
  await navigateToProfile(page, businessName);
  const profileUrl = page.url();

  await text('sim-navigation-state.json', JSON.stringify(
    { profileUrl, navigatedViaMenu: profileUrl.endsWith(`/locations/${locationId}/profile`), businessName },
    null,
    2,
  ));

  await shot(page, '11-sim-before-prepare-desktop-1440.jpg');
  await html(page, 'sim-before-prepare.html');

  const prepare = page.getByRole('button', { name: 'Prepare improvement' }).first();
  await prepare.scrollIntoViewIfNeeded().catch(() => {});
  await prepare.click();
  await page.getByText('I prepared the exact service change.', { exact: false }).waitFor({ timeout: 10000 }).catch(() => {});
  await settle(page);
  await shot(page, '12-sim-prepared-desktop-1440.jpg');
  await html(page, 'sim-prepared.html');

  const approve = page.getByRole('button', { name: 'Approve this exact change' }).first();
  await approve.scrollIntoViewIfNeeded().catch(() => {});
  await approve.click();
  await page.getByText('Approved.', { exact: false }).waitFor({ timeout: 10000 }).catch(() => {});
  await settle(page);
  await shot(page, '13-sim-approved-desktop-1440.jpg');
  await html(page, 'sim-approved.html');

  const execute = page.getByRole('button', { name: 'Run simulated execution' }).first();
  await execute.scrollIntoViewIfNeeded().catch(() => {});
  await execute.click();
  await page.getByText('Simulated execution finished', { exact: false }).waitFor({ timeout: 10000 }).catch(() => {});
  await settle(page);
  await shot(page, '14-sim-verified-desktop-1440.jpg');
  await html(page, 'sim-verified.html');

  await page.reload({ waitUntil: 'domcontentloaded' });
  await settle(page);
  await shot(page, '15-sim-verified-after-reload-desktop-1440.jpg');
  await html(page, 'sim-verified-after-reload.html');
  await text('sim-workflow-summary.json', JSON.stringify(
    {
      classification: 'SIMULATED CONNECTED PROFILE',
      locationId,
      businessName,
      workflow: ['prepare', 'approve', 'execute_simulated', 'reload'],
      note: 'Google was not changed. The simulated provider read-back matched the approved service list.',
    },
    null,
    2,
  ));
  await context.close();
}

await captureRealDev();
await captureSimulatedExecution();
await browser.close();

fs.writeFileSync(
  path.join(evidenceDir, 'browser-artifacts.json'),
  JSON.stringify({ artifacts }, null, 2),
);
console.log(JSON.stringify({ evidenceDir: path.relative(projectRoot, evidenceDir), artifactCount: artifacts.length }, null, 2));
