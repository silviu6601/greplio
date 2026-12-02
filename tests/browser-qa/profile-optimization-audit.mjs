import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = path.join(ROOT, 'docs', 'ai-gbp-manager', 'screenshots');
const EVIDENCE = path.join(ROOT, 'docs', 'ai-gbp-manager', 'evidence');
const BASE = (process.env.PLAYWRIGHT_BASE_URL || 'https://dev.greplio.com').replace(/\/$/, '');
const CUSTOMER = { email: process.env.PHASE5_CUSTOMER_EMAIL, password: process.env.PHASE5_CUSTOMER_PASSWORD };
const ADMIN = { email: process.env.PHASE5_ADMIN_EMAIL, password: process.env.PHASE5_ADMIN_PASSWORD };
const PROFILE_URL = process.env.PHASE5_PROFILE_URL;
const REQUEST_URL = process.env.PHASE5_REQUEST_URL;
const VIEWPORTS = [['320', 320, 720], ['390', 390, 844], ['768', 768, 1024], ['1440', 1440, 1000]];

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

async function pageContext(browser, viewport, report) {
  const context = await browser.newContext({ viewport: { width: viewport[1], height: viewport[2] } });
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

  return { context, page };
}

async function capture(page, viewport, name, report) {
  await page.waitForTimeout(400);
  const overflow = await page.evaluate(() => Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth));
  const csp = await page.evaluate(() => window.__cspViolations || []);
  const file = path.join(OUT, `phase5-${viewport}-${name}.png`);
  await page.screenshot({ path: file, fullPage: false });
  report.pages.push({ viewport, name, overflow, csp, screenshot: path.relative(ROOT, file) });
  if (overflow) report.issues.push(`${viewport}/${name}: horizontal overflow ${overflow}px`);
  if (csp.length) report.issues.push(`${viewport}/${name}: CSP violations ${csp.length}`);
}

async function main() {
  required(CUSTOMER.email && CUSTOMER.password, 'Preserved customer credentials missing.');
  required(ADMIN.email && ADMIN.password, 'Temporary admin credentials missing.');
  required(PROFILE_URL && REQUEST_URL, 'Profile and request URLs are required.');
  fs.mkdirSync(OUT, { recursive: true });
  fs.mkdirSync(EVIDENCE, { recursive: true });
  const report = { pages: [], interactions: [], consoleErrors: [], pageErrors: [], issues: [] };
  const browser = await chromium.launch({ headless: true });

  for (const viewport of VIEWPORTS) {
    const customer = await pageContext(browser, viewport, report);
    await login(customer.page, CUSTOMER);
    await customer.page.goto(PROFILE_URL, { waitUntil: 'networkidle' });
    const profileText = (await customer.page.textContent('body')) || '';
    required(profileText.includes('Profile growth plan'), 'Profile growth plan page is missing.');
    required(
      profileText.includes('Review this change') || profileText.includes('What I found'),
      'Profile findings or approval action are missing.',
    );
    await capture(customer.page, viewport[0], 'customer-profile-plan', report);

    await customer.page.goto(REQUEST_URL, { waitUntil: 'networkidle' });
    const requestText = (await customer.page.textContent('body')) || '';

    if (viewport[0] === '390' && requestText.includes('Approve this change')) {
      required(requestText.includes('Approve this change'), 'Approval controls are missing.');
      required(requestText.includes('Not currently set'), 'Current value is missing.');
      required(requestText.includes('neighborhood coffee shop'), 'Proposed value is missing.');
      await capture(customer.page, viewport[0], 'customer-profile-approval', report);
      await customer.page.getByLabel('Approve this change').check();
      await customer.page.getByRole('button', { name: 'Send this to Greplio' }).click();
      await customer.page.waitForLoadState('networkidle');
      required(((await customer.page.textContent('body')) || '').includes("I've received this"), 'Approval did not complete.');
      await capture(customer.page, viewport[0], 'customer-profile-approved', report);
      report.interactions.push({ action: 'approve exact profile description', result: 'request completed and proposal approved' });
    } else {
      required(
        requestText.includes('Approve this change')
          || requestText.includes("I've received this")
          || requestText.includes('This request is completed.'),
        'Profile approval page is unavailable.',
      );
      await capture(
        customer.page,
        viewport[0],
        requestText.includes("I've received this") || requestText.includes('This request is completed.')
          ? 'customer-profile-approved'
          : 'customer-profile-approval',
        report,
      );
    }
    await customer.context.close();

    const admin = await pageContext(browser, viewport, report);
    await login(admin.page, ADMIN);
    await admin.page.goto(`${BASE}/admin/business-managers`, { waitUntil: 'networkidle' });
    const managerText = (await admin.page.textContent('body')) || '';
    required(managerText.includes('Profile optimization'), 'Admin profile optimization view is missing.');
    required(managerText.includes('Improve the business description'), 'Admin proposal is missing.');
    await capture(admin.page, viewport[0], 'admin-profile-optimization', report);

    await admin.page.goto(`${BASE}/admin/ai-brain/profile_optimisation`, { waitUntil: 'networkidle' });
    required(((await admin.page.textContent('body')) || '').includes('Google Business Profile optimization'), 'Profile intelligence module is missing.');
    await capture(admin.page, viewport[0], 'admin-profile-intelligence', report);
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
  fs.writeFileSync(path.join(EVIDENCE, 'phase5-browser-audit.json'), JSON.stringify(report, null, 2));
  console.log(JSON.stringify({ ...report.summary, issues: report.issues }, null, 2));

  if (report.issues.length || report.consoleErrors.length || report.pageErrors.length) process.exit(2);
}

main().catch((error) => {
  console.error('PROFILE_OPTIMIZATION_AUDIT_FAILED:', String(error.message || error));
  process.exit(1);
});
