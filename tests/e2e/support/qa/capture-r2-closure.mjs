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
  process.env.QA_EVIDENCE_DIR || 'docs/ai-gbp-manager/evidence/r2/2026-12-20-r2-final',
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

/**
 * Wait for the page to finish loading and for Alpine/Filament transitions to
 * settle. The readiness probe is a real DOM signal; the short timeout only
 * covers the remaining transition frames.
 */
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

async function login(page, baseUrl, email, password) {
  await page.goto('/login');
  await page.locator('input[name="email"]').fill(email);
  await page.locator('input[name="password"]').fill(password);
  await page.locator('button[type="submit"]').first().click();
  await page.waitForURL(/\/dashboard\//, { timeout: 45000 });
  await settle(page);
  return page.url();
}

async function openLocationMenu(page, locationName) {
  const card = page.getByText(locationName, { exact: false }).first();
  await card.scrollIntoViewIfNeeded().catch(() => {});
  const manage = page.getByRole('button', { name: 'Manage location' }).first();
  await manage.click();
  await page.getByRole('menuitem', { name: 'Profile growth plan' }).waitFor({ timeout: 10000 });
}

async function navigateViaMenu(page, locationName, itemName) {
  await openLocationMenu(page, locationName);
  await page.getByRole('menuitem', { name: itemName }).click();
  await settle(page);
}

/**
 * Authenticated DEV journey with real navigation (no hardcoded location URL).
 */
async function captureRealDev() {
  const context = await browser.newContext({
    baseURL: 'https://dev.greplio.com',
    viewport: { width: 1440, height: 1000 },
  });
  const page = await context.newPage();
  const errors = [];
  page.on('console', (message) => {
    if (message.type() === 'error') {
      errors.push(message.text());
    }
  });

  await page.goto('/login');
  await shot(page, '01-login-desktop-1440.jpg');
  await html(page, 'dev-login.html');

  await login(page, 'https://dev.greplio.com', process.env.PLAYWRIGHT_EMAIL, process.env.PLAYWRIGHT_PASSWORD);
  await shot(page, '02-dashboard-desktop-1440.jpg');
  await html(page, 'dev-dashboard.html');

  const businessName = 'NeoQRcode';
  await navigateViaMenu(page, businessName, 'Profile growth plan');
  const profileUrl = page.url();
  await shot(page, '04-profile-connection-status-desktop-1440.jpg');
  await html(page, 'dev-profile-status.html');

  const navigatedViaMenu = profileUrl.includes('/locations/') && profileUrl.endsWith('/profile');
  await text('dev-navigation-state.json', JSON.stringify(
    { dashboardUrlAfterLogin: page.url(), profileUrl, navigatedViaMenu, businessName },
    null,
    2,
  ));

  await page.reload({ waitUntil: 'domcontentloaded' });
  await settle(page);
  const afterReload = page.url();
  await text('dev-reload-state.json', JSON.stringify(
    { profileUrl, afterReload, persistedLocationContext: afterReload === profileUrl },
    null,
    2,
  ));

  await text('dev-console-errors.json', JSON.stringify({ errors }, null, 2));
  await context.close();
}

/**
 * Local simulated journey: fresh mobile session, responsive resize, real menu
 * navigation, profile lifecycle states and the Content Manager.
 */
async function captureSimulated() {
  const baseURL = localEnv.PLAYWRIGHT_BASE_URL || 'http://127.0.0.1:8010';
  const tenant = localEnv.PLAYWRIGHT_TENANT_UUID || '2da49cf5-129b-4fac-93fb-628e7322a8b1';
  const locationId = localEnv.PLAYWRIGHT_LOCATION_ID || '75';
  const businessName = 'Radiant Plumbing, Air Conditioning, & Electrical (simulated connection)';

  // Desktop navigation: click through the real location menu.
  {
    const context = await browser.newContext({ baseURL, viewport: { width: 1440, height: 1000 } });
    const page = await context.newPage();
    await login(page, baseURL, localEnv.PLAYWRIGHT_EMAIL, localEnv.PLAYWRIGHT_PASSWORD);
    await shot(page, '10-sim-dashboard-desktop-1440.jpg');
    await html(page, 'sim-dashboard.html');

    await navigateViaMenu(page, businessName, 'Profile growth plan');
    const profileUrl = page.url();
    await text('sim-navigation-state.json', JSON.stringify(
      { profileUrl, navigatedViaMenu: profileUrl.endsWith(`/locations/${locationId}/profile`), businessName },
      null,
      2,
    ));
    await shot(page, '11-sim-profile-desktop-1440.jpg');
    await html(page, 'sim-profile.html');

    await page.goto(`/dashboard/${tenant}/dashboard`);
    await settle(page);
    await navigateViaMenu(page, businessName, 'Content manager');
    await shot(page, '12-sim-content-manager-desktop-1440.jpg');
    await html(page, 'sim-content-manager.html');
    await context.close();
  }

  // Fresh mobile session (Path A): a brand new 390px context, not a resize.
  {
    const context = await browser.newContext({
      baseURL,
      viewport: { width: 390, height: 844 },
      isMobile: true,
      hasTouch: true,
    });
    const page = await context.newPage();
    await login(page, baseURL, localEnv.PLAYWRIGHT_EMAIL, localEnv.PLAYWRIGHT_PASSWORD);
    await shot(page, '13-sim-mobile-dashboard-fresh-390.jpg');

    const sidebar = page.locator('[x-data^="filamentSidebar"]').first();
    const sidebarOpenInitially = await sidebar.evaluate((el) => el.classList.contains('fi-sidebar-open')).catch(() => false);
    await text('sim-mobile-sidebar-state.json', JSON.stringify({ sidebarOpenInitially }, null, 2));

    const openButton = page.getByRole('button', { name: 'Expand sidebar' });
    if (await openButton.count()) {
      await openButton.first().click();
      await page.waitForTimeout(350);
      await shot(page, '14-sim-mobile-sidebar-open-390.jpg');
    }

    // Close the drawer through the dismiss overlay (the standard mobile
    // pattern). The topbar is inert while the drawer is open, so the overlay
    // is the interactive close target.
    const overlay = page.locator('.fi-sidebar-close-overlay');
    if (await overlay.count()) {
      const box = await overlay.boundingBox();
      if (box && box.width > 0) {
        await page.mouse.click(box.x + Math.max(330, box.width - 20), box.y + box.height - 60);
        await page.waitForFunction(() => {
          const el = document.querySelector('.fi-sidebar-close-overlay');
          return el === null || getComputedStyle(el).display === 'none';
        }, { timeout: 5000 }).catch(() => {});
        await page.waitForFunction(() => {
          const el = document.querySelector('.fi-main-sidebar');
          return el === null || !el.classList.contains('fi-sidebar-open');
        }, { timeout: 5000 }).catch(() => {});
        await shot(page, '15-sim-mobile-sidebar-closed-390.jpg');
      }
    }

    await navigateViaMenu(page, businessName, 'Profile growth plan');
    await shot(page, '16-sim-mobile-profile-390.jpg');
    await html(page, 'sim-mobile-profile.html');

    await page.goto(`/dashboard/${tenant}/dashboard`);
    await settle(page);
    await navigateViaMenu(page, businessName, 'Content manager');
    await shot(page, '17-sim-mobile-content-manager-390.jpg');
    await context.close();
  }

  // Responsive resize (Path B): desktop to narrow and back.
  {
    const context = await browser.newContext({ baseURL, viewport: { width: 1440, height: 1000 } });
    const page = await context.newPage();
    await login(page, baseURL, localEnv.PLAYWRIGHT_EMAIL, localEnv.PLAYWRIGHT_PASSWORD);
    await page.setViewportSize({ width: 390, height: 844 });
    await settle(page);
    await shot(page, '18-sim-resized-1440-to-390.jpg');

    const widths = [
      ['320', { width: 320, height: 844 }],
      ['768', { width: 768, height: 1024 }],
    ];
    for (const [label, size] of widths) {
      await page.setViewportSize(size);
      await settle(page);
      await shot(page, `19-sim-resized-${label}.jpg`);
    }
    await context.close();
  }
}

await captureRealDev();
await captureSimulated();
await browser.close();

fs.writeFileSync(
  path.join(evidenceDir, 'browser-artifacts.json'),
  JSON.stringify({ artifacts }, null, 2),
);
console.log(JSON.stringify({ evidenceDir: path.relative(projectRoot, evidenceDir), artifactCount: artifacts.length }, null, 2));
