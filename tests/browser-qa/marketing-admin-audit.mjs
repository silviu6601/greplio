/**
 * Greplio marketing (super-admin) browser audit.
 *
 * Renders every Marketing surface at 1440 / 768 / 390, records screenshots,
 * console errors, page errors, CSP violations and horizontal overflow, and
 * performs NO external action (no AI generation click, no publishing).
 *
 * Credentials are supplied through the environment by the operator/agent
 * (never stored in the repository, never printed).
 */
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright-core';
import { ensureDirs, makeContactSheet, runId, SCREENSHOTS_DIR, REPORTS_DIR } from './common.mjs';

const BASE = process.env.MARKETING_QA_BASE_URL || 'https://dev.greplio.com';
const EMAIL = process.env.MARKETING_QA_ADMIN_EMAIL;
const PASSWORD = process.env.MARKETING_QA_ADMIN_PASSWORD;

const PAGES = [
  ['marketing-overview', '/admin/marketing/overview'],
  ['marketing-social-posts', '/admin/marketing-posts'],
  ['marketing-social-post-create', '/admin/marketing-posts/create'],
  ['marketing-content-calendar', '/admin/marketing/content-calendar'],
  ['marketing-social-accounts', '/admin/marketing/social-accounts'],
  ['marketing-blog-automation', '/admin/marketing/blog-automation'],
  ['marketing-settings', '/admin/marketing/settings'],
  ['marketing-content-pillars', '/admin/marketing-content-pillars'],
  ['marketing-approved-facts', '/admin/marketing-product-facts'],
  ['marketing-claim-safety', '/admin/marketing-forbidden-claims'],
  ['blog-posts-integration', '/admin/blog-posts'],
];

const VIEWPORTS = [
  ['desktop', 1440, 1000],
  ['tablet', 768, 1024],
  ['mobile', 390, 844],
];

function assertCredentials() {
  if (!EMAIL || !PASSWORD) {
    throw new Error('MARKETING_QA_ADMIN_EMAIL / MARKETING_QA_ADMIN_PASSWORD are required (provided via environment only).');
  }
}

async function login(page) {
  await page.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.waitForTimeout(1200);

  const email = page.locator('input[name="email"], input[type="email"]').first();
  await email.waitFor({ state: 'visible', timeout: 30000 });
  await email.fill(EMAIL);
  await page.locator('input[name="password"], input[type="password"]').first().fill(PASSWORD);
  await page.locator('form button[type="submit"]').first().click();
  await page.waitForTimeout(3500);

  if (page.url().includes('/login')) {
    throw new Error('Admin login did not complete.');
  }
}

async function main() {
  assertCredentials();
  ensureDirs();

  const id = runId();
  const report = {
    id,
    base: BASE,
    startedAt: new Date().toISOString(),
    pages: [],
    screenshots: [],
    findings: [],
  };

  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });

  // Real CSP violations (not the mere presence of a report-only header).
  await context.addInitScript(() => {
    window.__cspViolations = [];
    document.addEventListener('securitypolicyviolation', (event) => {
      window.__cspViolations.push(`${event.violatedDirective}: ${event.blockedURI}`);
    });
  });

  const page = await context.newPage();

  const consoleErrors = [];
  const pageErrors = [];
  const cspViolations = [];

  page.on('console', (message) => {
    if (message.type() === 'error') {
      consoleErrors.push(message.text().slice(0, 300));
    }
  });
  page.on('pageerror', (error) => pageErrors.push(String(error && error.message ? error.message : error).slice(0, 300)));
  page.on('response', (response) => {
    if (response.status() >= 400 && /\/admin\/marketing/.test(response.url())) {
      report.findings.push(`HTTP ${response.status()} ${response.url()}`);
    }
  });

  await login(page);

  for (const [name, pathName] of PAGES) {
    const url = `${BASE}${pathName}`;
    const beforeConsole = consoleErrors.length;
    const beforePage = pageErrors.length;

    const response = await page.goto(url, { waitUntil: 'networkidle', timeout: 60000 }).catch(() => null);
    await page.waitForTimeout(1200);

    const status = response ? response.status() : 0;
    const overflow = await page.evaluate(() => {
      const doc = document.documentElement;
      return Math.max(0, doc.scrollWidth - doc.clientWidth);
    });

    cspViolations.push(...await page.evaluate(() => window.__cspViolations || []));

    const entry = {
      name,
      url,
      status,
      overflow,
      consoleErrors: consoleErrors.length - beforeConsole,
      pageErrors: pageErrors.length - beforePage,
    };

    for (const [viewportName, width, height] of VIEWPORTS) {
      await page.setViewportSize({ width, height });
      await page.reload({ waitUntil: 'networkidle', timeout: 60000 }).catch(() => {});
      await page.waitForTimeout(800);

      const file = path.join(SCREENSHOTS_DIR, `marketing-${name}-${viewportName}-${id}.png`);
      await page.screenshot({ path: file, fullPage: false });
      report.screenshots.push({ file, page: name, viewport: viewportName });

      const widthOverflow = await page.evaluate(() => {
        const doc = document.documentElement;
        return Math.max(0, doc.scrollWidth - doc.clientWidth);
      });

      entry.overflow = Math.max(entry.overflow, widthOverflow);
    }

    await page.setViewportSize({ width: 1440, height: 1000 });

    if (status !== 200) {
      report.findings.push(`${name}: unexpected HTTP ${status}`);
    }
    if (entry.overflow > 0) {
      report.findings.push(`${name}: horizontal overflow ${entry.overflow}px`);
    }

    const pageCsp = await page.evaluate(() => window.__cspViolations || []);
    if (pageCsp.length) {
      cspViolations.push(...pageCsp);
    }

    report.pages.push(entry);
  }

  report.consoleErrors = consoleErrors;
  report.pageErrors = pageErrors;
  report.cspViolations = cspViolations;

  if (consoleErrors.length) {
    report.findings.push(`${consoleErrors.length} console error(s)`);
  }
  if (pageErrors.length) {
    report.findings.push(`${pageErrors.length} page error(s)`);
  }
  if (cspViolations.length) {
    report.findings.push(`${cspViolations.length} CSP violation(s)`);
  }

  const sheet = path.join(REPORTS_DIR, `marketing-admin-contact-sheet-${id}.png`);
  makeContactSheet(report.screenshots.map((entry) => entry.file), sheet);
  report.contactSheet = sheet;
  report.finishedAt = new Date().toISOString();

  const reportFile = path.join(REPORTS_DIR, `marketing-admin-audit-${id}.json`);
  fs.writeFileSync(reportFile, JSON.stringify(report, null, 2), { mode: 0o600 });
  report.reportFile = reportFile;

  await browser.close();

  console.log(JSON.stringify({
    report: reportFile,
    contactSheet: sheet,
    pages: report.pages.length,
    horizontalOverflow: report.pages.reduce((max, entry) => Math.max(max, entry.overflow), 0),
    consoleErrors: consoleErrors.length,
    pageErrors: pageErrors.length,
    cspViolations: cspViolations.length,
    findings: report.findings,
  }, null, 2));

  if (report.findings.length) {
    process.exit(2);
  }
}

main().catch((error) => {
  console.error('MARKETING_ADMIN_AUDIT_FAILED:', String(error && error.message ? error.message : error));
  process.exit(1);
});
