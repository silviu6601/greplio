/**
 * Phase 1 browser evidence: auth pages, preserved customer welcome, admin and
 * AI Brain at 390px and 1440px.
 *
 * No provider write, publishing, messaging or billing action is performed.
 * Customer credentials come from .env (never printed); the temporary admin
 * account is supplied by the operator through the environment.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const PROJECT_ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');

function envValue(name) {
  const file = path.join(PROJECT_ROOT, '.env');
  if (!fs.existsSync(file)) return undefined;
  const line = fs.readFileSync(file, 'utf8').split(/\r?\n/).find((entry) => entry.startsWith(`${name}=`));
  return line ? line.slice(name.length + 1).trim() : undefined;
}

const BASE = (envValue('PLAYWRIGHT_BASE_URL') || 'https://dev.greplio.com')
  .replace(/\/login\/?$/, '')
  .replace(/\/$/, '');
const CUSTOMER_EMAIL = envValue('PLAYWRIGHT_EMAIL');
const CUSTOMER_PASSWORD = envValue('PLAYWRIGHT_PASSWORD');
const ADMIN_EMAIL = process.env.PHASE1_ADMIN_EMAIL;
const ADMIN_PASSWORD = process.env.PHASE1_ADMIN_PASSWORD;
const OUT = path.join(PROJECT_ROOT, 'docs', 'ai-gbp-manager', 'screenshots');
const EVIDENCE = path.join(PROJECT_ROOT, 'docs', 'ai-gbp-manager', 'evidence');

const VIEWPORTS = [
  ['mobile-390', 390, 844],
  ['desktop-1440', 1440, 1000],
];

function assertCredentials() {
  if (!CUSTOMER_EMAIL || !CUSTOMER_PASSWORD || !ADMIN_EMAIL || !ADMIN_PASSWORD) {
    throw new Error('Phase 1 QA credentials are missing from the environment/.env.');
  }
}

async function login(page, email, password) {
  await page.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.waitForTimeout(800);
  await page.waitForSelector('input[name="email"], input[type="email"]', { state: 'visible', timeout: 30000 }).catch(async (error) => {
    throw new Error(`Login form not found at ${page.url()}: ${error.message}`);
  });
  await page.locator('input[name="email"], input[type="email"]').first().fill(email);
  await page.locator('input[name="password"], input[type="password"]').first().fill(password);
  await page.locator('form button[type="submit"]').first().click();
  await page.waitForTimeout(3500);

  if (page.url().includes('/login')) {
    throw new Error('Login did not complete.');
  }
}

async function capture(page, name, viewportName, url, findings) {
  const beforeErrors = findings.consoleErrors.length + findings.pageErrors.length;

  const response = await page.goto(url, { waitUntil: 'networkidle', timeout: 60000 }).catch(() => null);
  await page.waitForTimeout(1000);

  const overflow = await page.evaluate(() => Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth));
  const csp = await page.evaluate(() => window.__cspViolations || []);
  const status = response ? response.status() : 0;
  const file = path.join(OUT, `${viewportName}-${name}.png`);
  await page.screenshot({ path: file, fullPage: false });

  const entry = {
    name,
    viewport: viewportName,
    url,
    status,
    overflow,
    csp,
    consoleErrors: findings.consoleErrors.length + findings.pageErrors.length - beforeErrors,
    screenshot: path.relative(PROJECT_ROOT, file),
  };

  findings.pages.push(entry);

  if (status !== 200) {
    findings.issues.push(`${name}/${viewportName}: HTTP ${status}`);
  }
  if (overflow > 0) {
    findings.issues.push(`${name}/${viewportName}: horizontal overflow ${overflow}px`);
  }
  if (csp.length) {
    findings.issues.push(`${name}/${viewportName}: CSP violations ${csp.length}`);
  }
  if (entry.consoleErrors > 0) {
    findings.issues.push(`${name}/${viewportName}: console/page errors ${entry.consoleErrors}`);
  }

  return entry;
}

async function main() {
  assertCredentials();
  fs.mkdirSync(OUT, { recursive: true });
  fs.mkdirSync(EVIDENCE, { recursive: true });

  const findings = { consoleErrors: [], pageErrors: [], pages: [], issues: [] };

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
    if (message.type() === 'error') {
      findings.consoleErrors.push(message.text().slice(0, 300));
    }
  });
  page.on('pageerror', (error) => findings.pageErrors.push(String(error.message || error).slice(0, 300)));

  for (const [viewportName, width, height] of VIEWPORTS) {
    await page.setViewportSize({ width, height });
    await page.context().clearCookies();

    for (const [name, url] of [
      ['login', `${BASE}/login`],
      ['register', `${BASE}/register`],
      ['password-reset', `${BASE}/password/reset`],
    ]) {
      await capture(page, name, viewportName, url, findings);
    }

    await login(page, CUSTOMER_EMAIL, CUSTOMER_PASSWORD);
    const welcome = await capture(page, 'welcome', viewportName, `${BASE}/dashboard`, findings);
    const welcomeBody = await page.textContent('body');
    if (!welcomeBody?.includes('Add your first location')) {
      findings.issues.push(`welcome/${viewportName}: primary action missing`);
    }
    welcome.title = 'welcome';

    await page.context().clearCookies();
    await login(page, ADMIN_EMAIL, ADMIN_PASSWORD);
    await capture(page, 'admin', viewportName, `${BASE}/admin`, findings);
    const aiBrain = await capture(page, 'ai-brain', viewportName, `${BASE}/admin/ai-brain`, findings);
    const aiBrainBody = await page.textContent('body');
    if (!aiBrainBody?.includes('Feature registry')) {
      findings.issues.push(`ai-brain/${viewportName}: registry missing`);
    }
    aiBrain.title = 'ai-brain';
  }

  await browser.close();

  findings.generatedAt = new Date().toISOString();
  findings.baseUrl = BASE;
  findings.screenshots = findings.pages.map((entry) => entry.screenshot);
  findings.summary = {
    pages: findings.pages.length,
    maxOverflow: Math.max(0, ...findings.pages.map((entry) => entry.overflow)),
    consoleErrors: findings.consoleErrors.length,
    pageErrors: findings.pageErrors.length,
  };

  const reportFile = path.join(EVIDENCE, 'phase1-browser-audit.json');
  fs.writeFileSync(reportFile, JSON.stringify(findings, null, 2));

  console.log(JSON.stringify({ report: path.relative(PROJECT_ROOT, reportFile), ...findings.summary, issues: findings.issues }, null, 2));

  if (findings.issues.length) {
    process.exit(2);
  }
}

main().catch((error) => {
  console.error('PHASE1_BROWSER_AUDIT_FAILED:', String(error.message || error));
  process.exit(1);
});
