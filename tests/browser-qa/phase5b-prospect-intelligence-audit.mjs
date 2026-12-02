import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = path.join(ROOT, 'docs', 'ai-gbp-manager', 'screenshots');
const EVIDENCE = path.join(ROOT, 'docs', 'ai-gbp-manager', 'evidence');
const BASE = (process.env.PLAYWRIGHT_BASE_URL || 'http://127.0.0.1:8127').replace(/\/$/, '');
const ADMIN = {
  email: process.env.PHASE5B_ADMIN_EMAIL,
  password: process.env.PHASE5B_ADMIN_PASSWORD,
};
const CUSTOMER = {
  email: process.env.PHASE6_CUSTOMER_EMAIL,
  password: process.env.PHASE6_CUSTOMER_PASSWORD,
};
const DEV_ACCESS_CODE = process.env.PHASE5B_DEV_ACCESS_CODE;
const PROFILE_GUARD_URL = process.env.PHASE6_PROFILE_GUARD_URL;
const VIEWPORTS = [['320', 320, 720], ['390', 390, 844], ['768', 768, 1024], ['1440', 1440, 1000]];

const required = (condition, message) => {
  if (!condition) throw new Error(message);
};

async function pageContext(browser, viewport, report) {
  const context = await browser.newContext({ viewport: { width: viewport[1], height: viewport[2] }, acceptDownloads: true });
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
  await page.waitForTimeout(300);
  const overflow = await page.evaluate(() => Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth));
  const csp = await page.evaluate(() => window.__cspViolations || []);
  const file = path.join(OUT, `phase5b-${viewport}-${name}.png`);
  await page.screenshot({ path: file, fullPage: false });
  report.pages.push({ viewport, name, overflow, csp, screenshot: path.relative(ROOT, file) });
  if (overflow) report.issues.push(`${viewport}/${name}: horizontal overflow ${overflow}px`);
  if (csp.length) report.issues.push(`${viewport}/${name}: CSP violations ${csp.length}`);
}

async function login(page) {
  await page.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded' });
  await page.locator('input[name="email"]').fill(ADMIN.email);
  await page.locator('input[name="password"]').fill(ADMIN.password);
  await page.locator('form button[type="submit"]').first().click();
  await page.waitForTimeout(1000);
  required(!page.url().includes('/login'), 'Admin login failed.');
}

async function main() {
  required(ADMIN.email && ADMIN.password, 'Phase 5B admin QA credentials missing.');
  fs.mkdirSync(OUT, { recursive: true });
  fs.mkdirSync(EVIDENCE, { recursive: true });
  const report = { pages: [], interactions: [], consoleErrors: [], pageErrors: [], issues: [] };
  const browser = await chromium.launch({ headless: true });

  for (const viewport of VIEWPORTS) {
    const publicPage = await pageContext(browser, viewport, report);
    await publicPage.page.goto(`${BASE}/free-business-analysis`, { waitUntil: 'networkidle' });

    if (publicPage.page.url().includes('/prospect-access')) {
      required(DEV_ACCESS_CODE, 'Controlled DEV access code missing.');
      await publicPage.page.getByLabel('Access code').fill(DEV_ACCESS_CODE);
      await capture(publicPage.page, viewport[0], 'public-dev-access', report);
      await publicPage.page.getByRole('button', { name: 'Continue securely' }).click();
      await publicPage.page.waitForLoadState('networkidle');
    }

    required(((await publicPage.page.textContent('body')) || '').includes('Find my business'), 'Public search page is missing.');
    await capture(publicPage.page, viewport[0], 'public-search', report);

    await publicPage.page.getByLabel('Business name').fill('Northside Dental Care');
    await publicPage.page.getByLabel('City').fill('Chicago');
    await publicPage.page.getByRole('button', { name: 'Find my business' }).click();
    await publicPage.page.getByText('Nearby Dental').waitFor({ timeout: 30000 });
    await capture(publicPage.page, viewport[0], 'public-selection', report);

    await publicPage.page.getByRole('button', { name: /Northside Dental Care/ }).first().click();
    await publicPage.page.getByText('The most useful next steps').waitFor({ timeout: 30000 });
    required(((await publicPage.page.textContent('body')) || '').includes('I compared Northside Dental Care'), 'Actual comparison summary is missing.');
    await capture(publicPage.page, viewport[0], 'public-report', report);

    const shareHref = await publicPage.page.getByRole('link', { name: 'Open shareable report' }).getAttribute('href');
    required(shareHref, 'Stable shareable report link is missing.');
    const sharedPage = await publicPage.context.newPage();
    await sharedPage.goto(shareHref, { waitUntil: 'networkidle' });
    required(((await sharedPage.textContent('body')) || '').includes('Want me to manage the improvements?'), 'Shareable report CTA is missing.');
    await capture(sharedPage, viewport[0], 'public-share-report', report);
    await sharedPage.close();

    const pdfLink = publicPage.page.getByRole('link', { name: 'Download PDF' });
    const pdfHref = await pdfLink.getAttribute('href');
    required(pdfHref?.endsWith('/pdf'), 'PDF action is missing.');
    report.interactions.push({ viewport: viewport[0], action: 'public DEV access, exact search/selection, inline report and PDF action', result: 'completed' });
    await publicPage.context.close();

    const adminPage = await pageContext(browser, viewport, report);
    await login(adminPage.page);
    await adminPage.page.goto(`${BASE}/admin/prospect-desk`, { waitUntil: 'networkidle' });
    required(((await adminPage.page.textContent('body')) || '').includes('Analyze one public business'), 'Admin Prospect Desk is missing.');
    await capture(adminPage.page, viewport[0], 'admin-prospect-desk', report);

    await adminPage.page.goto(`${BASE}/admin/prospect-intelligence-settings`, { waitUntil: 'networkidle' });
    required(((await adminPage.page.textContent('body')) || '').includes('Controlled activation'), 'Prospect settings are missing.');
    await capture(adminPage.page, viewport[0], 'admin-prospect-settings', report);

    await adminPage.page.goto(`${BASE}/admin/profile-guards`, { waitUntil: 'networkidle' });
    required(((await adminPage.page.textContent('body')) || '').includes('Connected location guard status'), 'Admin Profile Guard is missing.');
    await capture(adminPage.page, viewport[0], 'admin-profile-guard', report);

    await adminPage.page.goto(`${BASE}/admin/ai-brain/policy_guard`, { waitUntil: 'networkidle' });
    required(((await adminPage.page.textContent('body')) || '').includes('Profile Guard'), 'Profile Guard AI Brain module is missing.');
    await capture(adminPage.page, viewport[0], 'admin-profile-guard-intelligence', report);

    await adminPage.page.goto(`${BASE}/admin/ai-brain/prospect_intelligence`, { waitUntil: 'networkidle' });
    required(((await adminPage.page.textContent('body')) || '').includes('Prospect Intelligence'), 'Prospect Intelligence AI Brain module is missing.');
    await capture(adminPage.page, viewport[0], 'admin-prospect-intelligence', report);
    await adminPage.context.close();

    if (CUSTOMER.email && CUSTOMER.password && PROFILE_GUARD_URL) {
      const customerPage = await pageContext(browser, viewport, report);
      await customerPage.page.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded' });
      await customerPage.page.locator('input[name="email"]').fill(CUSTOMER.email);
      await customerPage.page.locator('input[name="password"]').fill(CUSTOMER.password);
      await customerPage.page.locator('form button[type="submit"]').first().click();
      await customerPage.page.waitForTimeout(1000);
      await customerPage.page.goto(PROFILE_GUARD_URL, { waitUntil: 'networkidle' });
      required(((await customerPage.page.textContent('body')) || '').includes('Profile Guard'), 'Customer Profile Guard is missing.');
      await capture(customerPage.page, viewport[0], 'customer-profile-guard', report);
      await customerPage.context.close();
    }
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
  fs.writeFileSync(path.join(EVIDENCE, 'phase5b-browser-audit.json'), JSON.stringify(report, null, 2));
  console.log(JSON.stringify({ ...report.summary, issues: report.issues }, null, 2));

  if (report.issues.length || report.consoleErrors.length || report.pageErrors.length) process.exit(2);
}

main().catch((error) => {
  console.error('PHASE5B_PROSPECT_AUDIT_FAILED:', String(error.message || error));
  process.exit(1);
});
