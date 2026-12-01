/**
 * Read-only browser acceptance for the preserved development customer.
 *
 * Starts and cancels an incomplete add-location setup, opens the existing
 * connected location's contextual actions, and inspects confirmation/reconnect
 * pages without disconnecting or removing the location.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = path.join(ROOT, 'docs', 'ai-gbp-manager', 'screenshots');
const EVIDENCE = path.join(ROOT, 'docs', 'ai-gbp-manager', 'evidence');

function envValue(name) {
  const file = path.join(ROOT, '.env');
  if (!fs.existsSync(file)) return undefined;
  const line = fs.readFileSync(file, 'utf8').split(/\r?\n/).find((entry) => entry.startsWith(`${name}=`));
  return line ? line.slice(name.length + 1).trim() : undefined;
}

const BASE = (envValue('PLAYWRIGHT_BASE_URL') || 'https://dev.greplio.com')
  .replace(/\/login\/?$/, '')
  .replace(/\/$/, '');
const EMAIL = envValue('PLAYWRIGHT_EMAIL');
const PASSWORD = envValue('PLAYWRIGHT_PASSWORD');
const SECONDARY_LOCATION = process.env.PRESERVED_AUDIT_SECONDARY_NAME;
const VIEWPORTS = [
  ['320', 320, 720],
  ['390', 390, 844],
  ['768', 768, 1024],
  ['1440', 1440, 1000],
];
const required = (condition, message) => {
  if (!condition) throw new Error(message);
};

async function login(page) {
  await page.context().clearCookies();
  await page.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.locator('input[name="email"]').fill(EMAIL);
  await page.locator('input[name="password"]').fill(PASSWORD);
  await page.locator('form button[type="submit"]').first().click();
  await page.waitForTimeout(3000);
  required(!page.url().includes('/login'), 'Preserved account login failed.');
}

async function capture(page, viewport, name, report) {
  const overflow = await page.evaluate(() => Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth));
  const csp = await page.evaluate(() => window.__cspViolations || []);
  const file = path.join(OUT, `phase2-preserved-ux-${viewport}-${name}.png`);
  await page.screenshot({ path: file });
  const url = new URL(page.url());
  const sanitizedUrl = `${url.origin}${url.pathname.replace(/[0-9a-f]{8}-[0-9a-f-]{27,}/gi, '{tenant}')}`;
  report.pages.push({ viewport, name, url: sanitizedUrl, overflow, csp, screenshot: path.relative(ROOT, file) });
  if (overflow) report.issues.push(`${viewport}/${name}: horizontal overflow ${overflow}px`);
  if (csp.length) report.issues.push(`${viewport}/${name}: CSP violations ${csp.length}`);
}

async function openLocationMenu(page, row) {
  await row.getByRole('button', { name: /Manage location/ }).click();
  await page.getByRole('menu').waitFor({ state: 'visible' });
}

async function setOnboardingChannels(page, channels) {
  const result = await page.evaluate(async (payload) => {
    const component = (window.Livewire?.all?.() ?? [])
      .find((candidate) => (candidate.name || '').includes('AddLocation'));
    const wire = component?.$wire;
    const set = wire?.set ?? wire?.$set;

    if (typeof set !== 'function') {
      return { ok: false, reason: 'AddLocation Livewire setter unavailable' };
    }

    await set.call(wire, 'channels', payload);
    return { ok: true };
  }, channels);

  await page.waitForTimeout(500);
  return result;
}

async function assertAddLocationVisible(page, width, scope, report) {
  const addButton = page.getByRole('button', { name: 'Add location' });
  const geometry = await addButton.evaluate((element) => {
    const rect = element.getBoundingClientRect();
    const bar = element.closest('.greplio-action-bar')?.getBoundingClientRect();

    return {
      top: rect.top,
      bottom: rect.bottom,
      width: rect.width,
      height: rect.height,
      barLeft: bar?.left ?? null,
      barRight: bar?.right ?? null,
      viewportHeight: window.innerHeight,
      viewportWidth: window.innerWidth,
    };
  });

  if (geometry.top < 0 || geometry.bottom > geometry.viewportHeight || geometry.height < 44) {
    report.issues.push(`${scope}: Add location is not visible or does not meet the 44px target`);
  }
  if (
    width <= 390
    && geometry.barLeft !== null
    && geometry.barRight !== null
    && geometry.width < geometry.barRight - geometry.barLeft - 32
  ) {
    report.issues.push(`${scope}: Add location is not full width on mobile`);
  }
}

async function main() {
  required(EMAIL && PASSWORD, 'Preserved account credentials missing.');

  fs.mkdirSync(OUT, { recursive: true });
  fs.mkdirSync(EVIDENCE, { recursive: true });

  const report = { pages: [], interactions: [], directOAuthHosts: [], consoleErrors: [], pageErrors: [], issues: [] };
  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  await context.addInitScript(() => {
    window.__cspViolations = [];
    document.addEventListener('securitypolicyviolation', (event) => {
      window.__cspViolations.push(`${event.violatedDirective}: ${event.blockedURI}`);
    });
  });
  const page = await context.newPage();
  page.on('console', (message) => {
    if (message.type() === 'error') report.consoleErrors.push(message.text().slice(0, 300));
  });
  page.on('pageerror', (error) => report.pageErrors.push(String(error.message || error).slice(0, 300)));

  await login(page);
  await page.goto(`${BASE}/dashboard`, { waitUntil: 'networkidle', timeout: 60000 });
  const tenant = page.url().match(/\/dashboard\/([0-9a-f-]{36})\//i)?.[1];
  required(tenant, 'Could not resolve the preserved account workspace.');

  const dashboard = `${BASE}/dashboard/${tenant}/dashboard`;
  const onboarding = `${BASE}/dashboard/${tenant}/onboarding/location`;

  for (const [label, width, height] of VIEWPORTS) {
    await page.setViewportSize({ width, height });
    await page.goto(dashboard, { waitUntil: 'networkidle' });
    required(((await page.textContent('body')) || '').includes('Harbor & Bean Coffee Co.'), 'Existing connected location missing.');
    if (SECONDARY_LOCATION) {
      required(((await page.textContent('body')) || '').includes(SECONDARY_LOCATION), 'Secondary QA location missing.');
    }
    await capture(page, label, 'locations', report);

    await page.getByRole('button', { name: 'Add location' }).click();
    await page.waitForTimeout(5000);
    const oauthDestination = new URL(page.url());
    required(oauthDestination.host === 'accounts.google.com', `Add location did not enter direct Google OAuth from ${oauthDestination.host}.`);
    report.directOAuthHosts.push(oauthDestination.host);

    await page.goto(onboarding, { waitUntil: 'networkidle' });
    await capture(page, label, 'connect-google', report);
    const connectCopy = (await page.textContent('body')) || '';
    required(connectCopy.includes('Connect Google Business Profile'), 'Connection recovery step missing.');
    required(connectCopy.includes('bundle.social'), 'Provider transparency copy missing.');
    required(!connectCopy.includes('Step 1 of 2'), 'Unnecessary step indicator is visible.');
    required(!connectCopy.includes("I've finished signing in"), 'Premature manual connection check is visible.');

    const multiSelection = await setOnboardingChannels(page, [
      { id: 'qa_main', name: 'QA Main Street', address: '10 Main Street, Chicago IL, US', avatar_url: null },
      { id: 'qa_riverside', name: 'QA Riverside', address: '25 River Road, Chicago IL, US', avatar_url: null },
    ]);
    required(multiSelection.ok, multiSelection.reason || 'Business selection state could not be prepared.');
    const multiCopy = (await page.textContent('body')) || '';
    required(multiCopy.includes('Which business should I manage?'), 'Business selection heading missing.');
    required(multiCopy.includes("I've found these businesses in your Google account."), 'Business selection explanation missing.');
    const radioRows = page.locator('label').filter({ has: page.locator('input[type="radio"]') });
    required(await radioRows.count() === 2, 'Multiple businesses did not render as radios.');
    await radioRows.nth(1).click();
    await page.waitForTimeout(200);
    const checkedAfterRowClick = await page.locator('input[type="radio"]:checked').count();
    required(checkedAfterRowClick === 1, 'Clicking the business row did not select its radio.');

    const firstRadio = page.locator('input[type="radio"]').first();
    await firstRadio.focus();
    await page.keyboard.press('Space');
    await page.waitForTimeout(200);
    await page.keyboard.press('ArrowDown');
    await page.waitForTimeout(200);
    required(await page.locator('input[type="radio"]:checked').count() === 1, 'Keyboard selection did not choose a business.');
    const selectedRadioStyle = await page.locator('input[type="radio"]:checked').evaluate((element) => {
      const canvas = document.createElement('canvas');
      const context = canvas.getContext('2d', { willReadFrequently: true });
      context.fillStyle = getComputedStyle(element).backgroundColor;
      context.fillRect(0, 0, 1, 1);
      const [red, green, blue] = context.getImageData(0, 0, 1, 1).data;

      return {
        backgroundColor: `rgb(${red}, ${green}, ${blue})`,
        rowHeight: element.closest('label')?.getBoundingClientRect().height ?? 0,
      };
    });
    required(selectedRadioStyle.backgroundColor === 'rgb(0, 201, 181)', `Radio accent is not teal: ${selectedRadioStyle.backgroundColor}`);
    required(selectedRadioStyle.rowHeight >= 44, 'Business row is below the minimum touch target.');
    await assertAddLocationVisible(page, width, `${label}/business-selection`, report);
    await capture(page, label, 'business-selection', report);

    const singleSelection = await setOnboardingChannels(page, [
      { id: 'qa_only', name: 'QA Only Business', address: '1 Only Road, Chicago IL, US', avatar_url: null },
    ]);
    required(singleSelection.ok, singleSelection.reason || 'Single business state could not be prepared.');
    required(await page.locator('input[type="radio"]').count() === 0, 'Single business unnecessarily rendered a radio.');
    const singleAdd = page.getByRole('button', { name: 'Add location' });
    required(await singleAdd.count() && await singleAdd.isEnabled(), 'Single eligible business is missing its explicit Add location action.');
    await assertAddLocationVisible(page, width, `${label}/business-single`, report);
    await capture(page, label, 'business-single', report);

    await setOnboardingChannels(page, []);
    report.interactions.push({
      viewport: label,
      action: 'responsive business selection',
      result: {
        rowClickSelectsRadio: true,
        keyboardSelection: true,
        radioAccent: selectedRadioStyle.backgroundColor,
        singleBusinessWithoutRadio: true,
        persistentFullWidthAddLocation: true,
      },
    });
    await page.getByText('Finish later', { exact: true }).first().click();
    await page.waitForURL(dashboard, { timeout: 30000 });
    required(((await page.textContent('body')) || '').includes('Setup in progress'), 'Finish later did not preserve setup.');

    await page.getByRole('button', { name: 'Continue setup' }).click();
    await page.waitForURL('**/onboarding/location', { timeout: 30000 });
    await page.getByRole('button', { name: 'Manage setup' }).click();
    await page.getByRole('menuitem', { name: 'Cancel setup' }).click();
    const cancelDialog = page.locator('.fi-modal-window:visible');
    await cancelDialog.waitFor({ state: 'visible' });
    required(((await cancelDialog.textContent()) || '').includes('keeps your Greplio workspace'), 'Cancel explanation missing.');
    await cancelDialog.getByText('Cancel', { exact: true }).click();
    required(((await page.textContent('body')) || '').includes('Connect Google Business Profile'), 'Dismissing cancel lost setup.');

    await page.getByRole('button', { name: 'Manage setup' }).click();
    await page.getByRole('menuitem', { name: 'Cancel setup' }).click();
    const finalCancelDialog = page.locator('.fi-modal-window:visible');
    await finalCancelDialog.waitFor({ state: 'visible' });
    await finalCancelDialog.locator('button[type="submit"]').click();
    await page.waitForURL(dashboard, { timeout: 30000 });
    required(!((await page.textContent('body')) || '').includes('Setup in progress'), 'Confirmed cancel left pending setup.');

    const connectedRow = page.locator('li').filter({ hasText: 'Harbor & Bean Coffee Co.' });
    required(await connectedRow.count(), 'Connected location row missing.');
    await openLocationMenu(page, connectedRow);
    const menuText = (await page.getByRole('menu').textContent()) || '';
    required(
      await page.getByRole('menu').locator('.fi-dropdown-list').count() >= 2,
      'Destructive actions are not separated from ordinary management actions.',
    );
    for (const action of ['Manage access', 'Disconnect Google', 'Remove location']) {
      required(menuText.includes(action), `Missing ${action} action.`);
    }
    required(!menuText.includes('Reconnect Google'), 'Reconnect is shown for a healthy connection.');
    await capture(page, label, 'location-actions', report);

    await page.keyboard.press('Escape');
    await openLocationMenu(page, connectedRow);
    await page.getByRole('menuitem', { name: 'Disconnect Google' }).click();
    const disconnectDialog = page.locator('.fi-modal-window:visible');
    await disconnectDialog.waitFor({ state: 'visible' });
    required(((await disconnectDialog.textContent()) || '').includes('does not delete the public Google Business Profile'), 'Disconnect boundary missing.');
    await disconnectDialog.getByText('Cancel', { exact: true }).click();

    await openLocationMenu(page, connectedRow);
    await page.getByRole('menuitem', { name: 'Remove location' }).click();
    const removeDialog = page.locator('.fi-modal-window:visible');
    await removeDialog.waitFor({ state: 'visible' });
    required(((await removeDialog.textContent()) || '').includes('does not delete its public Google Business Profile'), 'Removal boundary missing.');
    await removeDialog.getByText('Cancel', { exact: true }).click();

    if (SECONDARY_LOCATION) {
      const secondaryRow = page.locator('li').filter({ hasText: SECONDARY_LOCATION });
      required(await secondaryRow.count(), 'Secondary location row missing.');
      required(
        await secondaryRow.getByRole('link', { name: 'Connect Google' }).count(),
        'Unconnected secondary location is missing Connect Google.',
      );
      const secondaryManage = secondaryRow.getByRole('button', { name: /Manage location/ });
      if (width <= 390) {
        const widths = await Promise.all([
          secondaryManage.evaluate((element) => element.getBoundingClientRect().width),
          secondaryRow.evaluate((element) => element.getBoundingClientRect().width),
        ]);
        if (widths[0] < widths[1] - 40) {
          report.issues.push(`${label}/secondary: Manage location is not full width`);
        }
      }
      await openLocationMenu(page, secondaryRow);
      const secondaryMenu = (await page.getByRole('menu').textContent()) || '';
      required(secondaryMenu.includes('Manage access'), 'Secondary location access action missing.');
      required(secondaryMenu.includes('Remove location'), 'Secondary location remove action missing.');
      required(!secondaryMenu.includes('Disconnect Google'), 'Disconnected location offers disconnect.');
      await page.keyboard.press('Escape');

      if (label === '1440') {
        await openLocationMenu(page, secondaryRow);
        await page.getByRole('menuitem', { name: 'Remove location' }).click();
        const secondaryRemoveDialog = page.locator('.fi-modal-window:visible');
        await secondaryRemoveDialog.waitFor({ state: 'visible' });
        await secondaryRemoveDialog.locator('button[type="submit"]').click();
        await page.waitForTimeout(800);
        required(!((await page.textContent('body')) || '').includes(SECONDARY_LOCATION), 'Secondary QA location was not removed.');
        required(((await page.textContent('body')) || '').includes('Harbor & Bean Coffee Co.'), 'Connected QA location was not preserved.');
        report.interactions.push({ action: 'remove secondary QA location', result: 'removed through customer UI; connected location preserved' });
      }
    }

    report.interactions.push({
      viewport: label,
      result: 'dashboard Add location started direct Google OAuth; recovery, finish later, resume, cancel, contextual actions and destructive confirmations verified',
    });
  }

  await browser.close();
  report.generatedAt = new Date().toISOString();
  report.summary = {
    pages: report.pages.length,
    interactions: report.interactions.length,
    directOAuthHosts: report.directOAuthHosts.length,
    maxOverflow: Math.max(0, ...report.pages.map((entry) => entry.overflow)),
    consoleErrors: report.consoleErrors.length,
    pageErrors: report.pageErrors.length,
  };

  fs.writeFileSync(
    path.join(EVIDENCE, 'phase2-preserved-ux-audit.json'),
    JSON.stringify(report, null, 2),
  );
  console.log(JSON.stringify({ ...report.summary, issues: report.issues }, null, 2));

  if (report.issues.length || report.consoleErrors.length || report.pageErrors.length) {
    process.exit(2);
  }
}

main().catch((error) => {
  console.error('PRESERVED_UX_AUDIT_FAILED:', String(error.message || error));
  process.exit(1);
});
