import { chromium } from '@playwright/test';
import dotenv from 'dotenv';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const projectRoot = path.resolve(__dirname, '..', '..', '..', '..');
dotenv.config({ path: path.join(projectRoot, '.env') });
const localEnv = dotenv.parse(fs.readFileSync(path.join(projectRoot, '.env.playwright'), 'utf8'));

const evidenceDir = path.join(
  projectRoot,
  process.env.QA_EVIDENCE_DIR || 'docs/ai-gbp-manager/evidence/r2/2026-12-20-r2-closure',
);
const screenshots = path.join(evidenceDir, 'screenshots');
const htmlDir = path.join(evidenceDir, 'html');
fs.mkdirSync(screenshots, { recursive: true });
fs.mkdirSync(htmlDir, { recursive: true });

const browser = await chromium.launch({ headless: true });
const artifacts = [];

async function shot(page, name, viewport = '1440') {
  await page.setViewportSize(viewport === 'mobile' ? { width: 390, height: 844 } : { width: 1440, height: 900 });
  const file = path.join(screenshots, name);
  await page.screenshot({ path: file, fullPage: true });
  artifacts.push(path.relative(projectRoot, file));
}

async function html(page, name) {
  const file = path.join(htmlDir, name);
  fs.writeFileSync(file, await page.content());
  artifacts.push(path.relative(projectRoot, file));
}

async function captureRealDev() {
  const context = await browser.newContext({ baseURL: 'https://dev.greplio.com' });
  const page = await context.newPage();
  const errors = [];
  page.on('console', (message) => {
    if (message.type() === 'error') {
      errors.push(message.text());
    }
  });

  await page.goto('/login');
  await shot(page, '01-login-desktop-1440.jpg', '1440');
  await shot(page, '01-login-mobile-390.jpg', 'mobile');
  await html(page, 'dev-login.html');

  await page.locator('input[name="email"]').fill(process.env.PLAYWRIGHT_EMAIL);
  await page.locator('input[name="password"]').fill(process.env.PLAYWRIGHT_PASSWORD);
  await page.locator('button[type="submit"]').first().click();
  await page.waitForURL(/\/dashboard\//, { timeout: 30000 });
  await shot(page, '02-dashboard-desktop-1440.jpg', '1440');
  await shot(page, '02-dashboard-mobile-390.jpg', 'mobile');
  await html(page, 'dev-dashboard.html');

  const tenant = '2411b9d8-ec49-11f1-99f0-920008085082';
  const locationSelection = page.getByText('NeoQRcode').first();
  const locationSelectionFile = path.join(screenshots, '03-location-selection-desktop-1440.jpg');
  await locationSelection.screenshot({ path: locationSelectionFile });
  artifacts.push(path.relative(projectRoot, locationSelectionFile));
  await html(page, 'dev-location-selection.html');

  await page.goto(`/dashboard/${tenant}/locations/76/profile`);
  await page.waitForLoadState('domcontentloaded');
  await shot(page, '04-profile-connection-status-desktop-1440.jpg', '1440');
  await shot(page, '04-profile-connection-status-mobile-390.jpg', 'mobile');
  await html(page, 'dev-profile-status.html');

  fs.writeFileSync(
    path.join(evidenceDir, 'dev-console-errors.json'),
    JSON.stringify({ errors }, null, 2),
  );
  artifacts.push(path.relative(projectRoot, path.join(evidenceDir, 'dev-console-errors.json')));
  await context.close();
}

async function captureSimulatedR2() {
  const context = await browser.newContext({
    baseURL: localEnv.PLAYWRIGHT_BASE_URL || 'http://127.0.0.1:8010',
  });
  const page = await context.newPage();
  const errors = [];
  page.on('console', (message) => {
    if (message.type() === 'error') {
      errors.push(message.text());
    }
  });

  await page.goto('/login');
  await page.locator('input[name="email"]').fill(localEnv.PLAYWRIGHT_EMAIL);
  await page.locator('input[name="password"]').fill(localEnv.PLAYWRIGHT_PASSWORD);
  await page.locator('button[type="submit"]').first().click();
  await page.waitForURL(/\/dashboard\//, { timeout: 30000 });

  const tenant = localEnv.PLAYWRIGHT_TENANT_UUID || '2da49cf5-129b-4fac-93fb-628e7322a8b1';
  await page.goto(`/dashboard/${tenant}/locations/75/profile`);
  await page.waitForLoadState('domcontentloaded');
  await shot(page, '05-sim-ready-to-prepare-desktop-1440.jpg', '1440');
  await shot(page, '05-sim-ready-to-prepare-mobile-390.jpg', 'mobile');
  await html(page, 'sim-ready-to-prepare.html');

  const prepare = page.getByRole('button', { name: 'Prepare improvement' });
  if (await prepare.count()) {
    await prepare.first().click();
    await page.getByText('Approve this exact change').first().waitFor({ timeout: 20000 });
  }
  await shot(page, '06-sim-prepared-desktop-1440.jpg', '1440');
  await html(page, 'sim-prepared.html');

  const approve = page.getByRole('button', { name: 'Approve this exact change' });
  if (await approve.count()) {
    await approve.first().click();
    await page.getByText('Manual handoff steps').first().waitFor({ timeout: 20000 });
  }
  await shot(page, '07-sim-approved-desktop-1440.jpg', '1440');
  await shot(page, '07-sim-approved-mobile-390.jpg', 'mobile');
  await html(page, 'sim-approved.html');

  fs.writeFileSync(
    path.join(evidenceDir, 'sim-console-errors.json'),
    JSON.stringify({ errors }, null, 2),
  );
  artifacts.push(path.relative(projectRoot, path.join(evidenceDir, 'sim-console-errors.json')));
  await context.close();
}

await captureRealDev();
await captureSimulatedR2();
await browser.close();

fs.writeFileSync(path.join(evidenceDir, 'browser-artifacts.json'), JSON.stringify({ artifacts }, null, 2));
console.log(JSON.stringify({ evidenceDir, artifacts }, null, 2));
