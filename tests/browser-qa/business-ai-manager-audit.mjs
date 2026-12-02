/**
 * Phase 4 browser acceptance using the preserved customer and a temporary
 * platform administrator. It performs no paid provider call and no Google write.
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

const BASE = (process.env.PLAYWRIGHT_BASE_URL || envValue('PLAYWRIGHT_BASE_URL') || 'https://dev.greplio.com')
  .replace(/\/login\/?$/, '')
  .replace(/\/$/, '');
const CUSTOMER = {
  email: process.env.PHASE4_CUSTOMER_EMAIL || envValue('PLAYWRIGHT_EMAIL'),
  password: process.env.PHASE4_CUSTOMER_PASSWORD || envValue('PLAYWRIGHT_PASSWORD'),
};
const ADMIN = {
  email: process.env.PHASE4_ADMIN_EMAIL,
  password: process.env.PHASE4_ADMIN_PASSWORD,
};
const REQUEST_URL = process.env.PHASE4_REQUEST_URL;
const PROPOSAL_TITLE = process.env.PHASE4_PROPOSAL_TITLE;
const VIEWPORTS = [
  ['320', 320, 720],
  ['390', 390, 844],
  ['768', 768, 1024],
  ['1440', 1440, 1000],
];
const required = (condition, message) => {
  if (!condition) throw new Error(message);
};

async function login(page, credentials) {
  await page.context().clearCookies();
  await page.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.locator('input[name="email"]').fill(credentials.email);
  await page.locator('input[name="password"]').fill(credentials.password);
  await page.locator('form button[type="submit"]').first().click();
  await page.waitForTimeout(2500);
  required(!page.url().includes('/login'), 'Login failed.');
}

async function capture(page, viewport, name, report) {
  await page.waitForTimeout(500);
  const overflow = await page.evaluate(() => Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth));
  const csp = await page.evaluate(() => window.__cspViolations || []);
  const file = path.join(OUT, `phase4-${viewport}-${name}.png`);
  await page.screenshot({ path: file, fullPage: false });
  report.pages.push({ viewport, name, overflow, csp, screenshot: path.relative(ROOT, file) });
  if (overflow) report.issues.push(`${viewport}/${name}: horizontal overflow ${overflow}px`);
  if (csp.length) report.issues.push(`${viewport}/${name}: CSP violations ${csp.length}`);
}

function observe(page, report) {
  page.on('console', (message) => {
    if (message.type() === 'error') report.consoleErrors.push(message.text().slice(0, 300));
  });
  page.on('pageerror', (error) => report.pageErrors.push(String(error.message || error).slice(0, 300)));
}

async function contextPage(browser, viewport, report) {
  const context = await browser.newContext({ viewport: { width: viewport[1], height: viewport[2] } });
  await context.addInitScript(() => {
    window.__cspViolations = [];
    document.addEventListener('securitypolicyviolation', (event) => {
      window.__cspViolations.push(`${event.violatedDirective}: ${event.blockedURI}`);
    });
  });
  const page = await context.newPage();
  observe(page, report);

  return { context, page };
}

async function lifecycle(page, report) {
  const card = page.locator('[data-testid^="proposal-"]').filter({ hasText: PROPOSAL_TITLE }).first();
  await card.scrollIntoViewIfNeeded();
  await card.getByTestId('approve-proposal').click();
  await page.waitForTimeout(800);
  required((await card.textContent()).includes('Approved'), 'Proposal approval did not update the browser state.');
  report.interactions.push({ action: 'approve proposal', result: 'approved in Admin AI Brain' });

  await card.getByTestId('activate-proposal').click();
  const activateDialog = page.locator('.fi-modal-window:visible');
  await activateDialog.waitFor({ state: 'visible' });
  await activateDialog.getByRole('button', { name: 'Activate version' }).click();
  await page.waitForTimeout(1000);
  required(await card.getByTestId('rollback-proposal').isVisible(), 'Activation did not expose rollback.');
  report.interactions.push({ action: 'activate proposal', result: 'active versions updated' });

  await card.getByTestId('rollback-proposal').click();
  const rollbackDialog = page.locator('.fi-modal-window:visible');
  await rollbackDialog.waitFor({ state: 'visible' });
  await rollbackDialog.getByRole('button', { name: 'Roll back' }).click();
  await page.waitForTimeout(1000);
  required((await card.textContent()).includes('Rolled_back') || (await card.textContent()).includes('Rolled back'), 'Rollback did not update the browser state.');
  report.interactions.push({ action: 'rollback proposal', result: 'previous active versions restored' });
}

async function main() {
  required(CUSTOMER.email && CUSTOMER.password, 'Preserved customer credentials missing.');
  required(ADMIN.email && ADMIN.password, 'Temporary platform admin credentials missing.');
  required(REQUEST_URL, 'PHASE4_REQUEST_URL missing.');
  required(PROPOSAL_TITLE, 'PHASE4_PROPOSAL_TITLE missing.');
  fs.mkdirSync(OUT, { recursive: true });
  fs.mkdirSync(EVIDENCE, { recursive: true });

  const report = { pages: [], interactions: [], consoleErrors: [], pageErrors: [], issues: [] };
  const browser = await chromium.launch({ headless: true });

  for (const viewport of VIEWPORTS) {
    const customer = await contextPage(browser, viewport, report);
    await login(customer.page, CUSTOMER);
    await customer.page.goto(`${BASE}/dashboard`, { waitUntil: 'networkidle' });
    const dashboard = (await customer.page.textContent('body')) || '';
    required(dashboard.includes('Harbor & Bean Coffee Co.'), 'Preserved business is missing from the customer dashboard.');
    await capture(customer.page, viewport[0], 'customer-business-manager', report);

    await customer.page.goto(REQUEST_URL, { waitUntil: 'networkidle' });
    const requestText = (await customer.page.textContent('body')) || '';
    required(
      requestText.includes('I need your help') || requestText.includes('Could you send me'),
      'Customer request content is missing.',
    );
    await capture(customer.page, viewport[0], 'customer-request', report);

    if (viewport[0] === '390') {
      const responses = [
        'Coffee shop',
        'Coffee and baked goods',
        'Monday to Friday, 08:00-18:00; closed weekends',
        'A neighborhood coffee shop serving coffee and baked goods.',
        'An authorized exterior photograph will be provided separately.',
      ];
      const fields = customer.page.locator('input[name^="fields["]');
      const count = await fields.count();
      required(count > 0, 'Customer request fields are missing.');

      for (let index = 0; index < count; index++) {
        await fields.nth(index).fill(responses[index] || 'Confirmed by the business.');
      }

      await customer.page.getByRole('button', { name: 'Send this to Greplio' }).click();
      await customer.page.waitForLoadState('networkidle');
      required(((await customer.page.textContent('body')) || '').includes("I've received this"), 'Customer request did not complete.');
      await capture(customer.page, viewport[0], 'customer-request-completed', report);
      report.interactions.push({ action: 'submit customer request', result: 'request completed through signed mobile page' });
    }
    await customer.context.close();

    const admin = await contextPage(browser, viewport, report);
    await login(admin.page, ADMIN);
    await admin.page.goto(`${BASE}/admin/ai-brain/business_manager`, { waitUntil: 'networkidle' });
    required(((await admin.page.textContent('body')) || '').includes('Business AI Manager'), 'Business Manager intelligence module missing.');
    await capture(admin.page, viewport[0], 'ai-brain-business-manager', report);

    await admin.page.goto(`${BASE}/admin/business-managers`, { waitUntil: 'networkidle' });
    const managerText = (await admin.page.textContent('body')) || '';
    required(managerText.includes('Harbor & Bean Coffee Co.'), 'Admin operational view is missing the connected business.');
    required(managerText.includes('Current growth plan'), 'Admin growth-plan summary is missing.');
    await capture(admin.page, viewport[0], 'admin-business-managers', report);

    if (viewport[0] === '1440') {
      await admin.page.goto(`${BASE}/admin/ai-brain/business_manager`, { waitUntil: 'networkidle' });
      await lifecycle(admin.page, report);
      await capture(admin.page, viewport[0], 'ai-brain-business-manager-rollback', report);

      await admin.page.goto(`${BASE}/admin/business-managers`, { waitUntil: 'networkidle' });
      const pause = admin.page.getByTestId('toggle-manager').first();
      const before = ((await pause.textContent()) || '').trim();
      await pause.click();
      await admin.page.waitForFunction((initial) => {
        const labels = [...document.querySelectorAll('button')]
          .map((button) => (button.textContent || '').trim())
          .filter((label) => label === 'Pause manager' || label === 'Resume manager');

        return labels.some((label) => label !== initial);
      }, before, { timeout: 15000 });
      const after = ((await admin.page.getByTestId('toggle-manager').first().textContent()) || '').trim();
      required(before !== after, 'Admin pause/resume action did not update.');
      await admin.page.getByTestId('toggle-manager').first().click();
      await admin.page.waitForFunction((initial) => {
        const labels = [...document.querySelectorAll('button')]
          .map((button) => (button.textContent || '').trim())
          .filter((label) => label === 'Pause manager' || label === 'Resume manager');

        return labels.includes(initial);
      }, before, { timeout: 15000 });
      const restored = ((await admin.page.getByTestId('toggle-manager').first().textContent()) || '').trim();
      required(restored === before, 'Admin pause/resume action did not restore the original state.');
      report.interactions.push({ action: 'pause/resume business manager', result: { before, after, restored } });
    }
    await admin.context.close();
  }

  await browser.close();
  report.generatedAt = new Date().toISOString();
  report.summary = {
    pages: report.pages.length,
    interactions: report.interactions.length,
    maxOverflow: Math.max(0, ...report.pages.map((entry) => entry.overflow)),
    consoleErrors: report.consoleErrors.length,
    pageErrors: report.pageErrors.length,
  };
  fs.writeFileSync(path.join(EVIDENCE, 'phase4-business-manager-browser.json'), JSON.stringify(report, null, 2));
  console.log(JSON.stringify({ ...report.summary, issues: report.issues }, null, 2));

  if (report.issues.length || report.consoleErrors.length || report.pageErrors.length) {
    process.exit(2);
  }
}

main().catch((error) => {
  console.error('BUSINESS_AI_MANAGER_AUDIT_FAILED:', String(error.message || error));
  process.exit(1);
});
