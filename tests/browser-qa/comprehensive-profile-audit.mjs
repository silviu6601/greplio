import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const BASE = (process.env.PLAYWRIGHT_BASE_URL || 'http://127.0.0.1:8127').replace(/\/$/, '');
const DATA_FILE = process.env.PROFILE_AUDIT_BROWSER_DATA;
const OUT = process.env.PROFILE_AUDIT_SCREENSHOT_DIR || path.join(ROOT, 'docs', 'ai-gbp-manager', 'screenshots');
const EVIDENCE = process.env.PROFILE_AUDIT_BROWSER_EVIDENCE || path.join(ROOT, 'docs', 'ai-gbp-manager', 'evidence', 'profile-audit-browser.json');
const EMAIL = process.env.PROFILE_AUDIT_QA_EMAIL;
const PASSWORD = process.env.PROFILE_AUDIT_QA_PASSWORD;
const VIEWPORTS = [['320', 320, 720], ['390', 390, 844], ['768', 768, 1024], ['1440', 1440, 1000]];

const required = (condition, message) => {
  if (!condition) throw new Error(message);
};

async function newPage(browser, viewport, audit) {
  const context = await browser.newContext({ viewport: { width: viewport[1], height: viewport[2] }, acceptDownloads: true });
  await context.addInitScript(() => {
    window.__cspViolations = [];
    document.addEventListener('securitypolicyviolation', (event) => {
      window.__cspViolations.push(`${event.violatedDirective}: ${event.blockedURI}`);
    });
  });
  const page = await context.newPage();
  page.on('console', (message) => {
    if (message.type() === 'error') audit.consoleErrors.push(message.text().slice(0, 300));
  });
  page.on('pageerror', (error) => audit.pageErrors.push(String(error.message || error).slice(0, 300)));

  return { context, page };
}

async function capture(page, viewport, name, audit) {
  await page.waitForTimeout(250);
  const body = (await page.textContent('body')) || '';
  const overflow = await page.evaluate(() => Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth));
  const csp = await page.evaluate(() => window.__cspViolations || []);
  const file = path.join(OUT, `profile-audit-${viewport}-${name}.png`);
  await page.screenshot({ path: file, fullPage: false });
  audit.pages.push({ viewport, name, overflow, csp, bodyExcerpt: body.replace(/\s+/g, ' ').trim().slice(0, 500), screenshot: file });

  if (overflow > 0) audit.issues.push(`${viewport}/${name}: horizontal overflow ${overflow}px`);
  if (csp.length > 0) audit.issues.push(`${viewport}/${name}: CSP violations ${csp.length}`);
}

async function login(page) {
  await page.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded' });
  await page.locator('input[name="email"]').fill(EMAIL);
  await page.locator('input[name="password"]').fill(PASSWORD);
  await page.locator('form button[type="submit"]').first().click();
  await page.waitForTimeout(1000);
  required(!page.url().includes('/login'), 'Profile-audit QA login failed.');
}

async function main() {
  required(EMAIL && PASSWORD, 'Profile-audit QA credentials are missing.');
  required(DATA_FILE && fs.existsSync(DATA_FILE), 'Profile-audit browser data file is missing.');
  fs.mkdirSync(OUT, { recursive: true });
  fs.mkdirSync(path.dirname(EVIDENCE), { recursive: true });
  const data = JSON.parse(fs.readFileSync(DATA_FILE, 'utf8'));
  const audit = { pages: [], interactions: [], consoleErrors: [], pageErrors: [], issues: [] };
  const browser = await chromium.launch({ headless: true });

  for (const viewport of VIEWPORTS) {
    const { context, page } = await newPage(browser, viewport, audit);
    await login(page);

    await page.goto(data.admin_audit_url, { waitUntil: 'networkidle' });
    required(((await page.textContent('body')) || '').includes('Capability registry'), 'Admin capability registry is missing.');
    await capture(page, viewport[0], 'admin-capability-registry', audit);

    await page.goto(data.ai_profile_url, { waitUntil: 'networkidle' });
    required(((await page.textContent('body')) || '').includes('Prompt registry'), 'Profile audit prompt registry is missing.');
    await capture(page, viewport[0], 'admin-profile-ai-brain', audit);

    await page.goto(data.ai_prospect_url, { waitUntil: 'networkidle' });
    required(((await page.textContent('body')) || '').includes('Prospect Intelligence'), 'Prospect AI Brain module is missing.');
    await capture(page, viewport[0], 'admin-prospect-ai-brain', audit);

    await page.goto(data.customer_profile_url, { waitUntil: 'networkidle' });
    required(((await page.textContent('body')) || '').includes('Profile growth plan'), 'Customer profile plan is missing.');
    const details = page.locator('details').first();
    if (await details.count()) {
      await details.locator('summary').click();
      audit.interactions.push({ viewport: viewport[0], action: 'expand customer section coverage', result: 'completed' });
    }
    await capture(page, viewport[0], 'customer-comprehensive-review', audit);
    await context.close();

    if (data.request_url) {
      const request = await newPage(browser, viewport, audit);
      await request.page.goto(data.request_url, { waitUntil: 'domcontentloaded' });
      required(((await request.page.textContent('body')) || '').includes('Approve this change'), 'Specific owner approval control is missing.');
      await capture(request.page, viewport[0], 'owner-specific-approval', audit);
      await request.context.close();
    }
  }

  const reportPage = await newPage(browser, ['390', 390, 844], audit);
  for (const [reportIndex, report] of data.reports.entries()) {
    await reportPage.page.goto(report.url, { waitUntil: 'networkidle' });
    required(((await reportPage.page.textContent('body')) || '').includes('Section-by-section public review'), `Public section analysis missing for ${report.business_name}.`);
    const details = reportPage.page.locator('details').first();
    if (await details.count()) {
      await details.locator('summary').click();
    }
    await capture(reportPage.page, '390', `public-${report.report_id}-report`, audit);
    audit.interactions.push({ viewport: '390', action: `public report and evidence section for ${report.business_name}`, result: 'completed' });

    if (reportIndex === 0) {
      const pdfResponse = await reportPage.page.request.get(report.pdf_url);
      required(pdfResponse.ok(), `PDF request failed for ${report.business_name}.`);
      const body = await pdfResponse.body();
      required(body.subarray(0, 4).toString() === '%PDF', `Invalid PDF response for ${report.business_name}.`);
      audit.interactions.push({ viewport: '390', action: `PDF evidence matches public report for ${report.business_name}`, result: 'valid PDF' });
    }
    await reportPage.page.waitForTimeout(1200);
  }
  await reportPage.context.close();

  const desktopReport = await newPage(browser, ['1440', 1440, 1000], audit);
  await desktopReport.page.goto(data.reports[0].url, { waitUntil: 'networkidle' });
  await capture(desktopReport.page, '1440', 'public-comprehensive-report', audit);
  await desktopReport.context.close();

  await browser.close();
  audit.generatedAt = new Date().toISOString();
  audit.summary = {
    pages: audit.pages.length,
    interactions: audit.interactions.length,
    maxOverflow: Math.max(0, ...audit.pages.map((entry) => entry.overflow)),
    consoleErrors: audit.consoleErrors.length,
    pageErrors: audit.pageErrors.length,
  };
  fs.writeFileSync(EVIDENCE, JSON.stringify(audit, null, 2));
  console.log(JSON.stringify({ ...audit.summary, issues: audit.issues }, null, 2));

  if (audit.issues.length || audit.consoleErrors.length || audit.pageErrors.length) process.exit(2);
}

main().catch((error) => {
  console.error('COMPREHENSIVE_PROFILE_AUDIT_BROWSER_FAILED:', String(error.message || error));
  process.exit(1);
});
