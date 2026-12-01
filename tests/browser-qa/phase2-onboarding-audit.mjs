/**
 * Phase 2 browser evidence: personal welcome copy, add-location onboarding,
 * Google Business Profile connection screen and the AI Brain communication
 * module at 390px and 1440px.
 *
 * No provider call, OAuth redirect, publishing or messaging is triggered by
 * this audit. Temporary QA identities are supplied via the environment and
 * removed by the caller afterwards.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const PROJECT_ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = path.join(PROJECT_ROOT, 'docs', 'ai-gbp-manager', 'screenshots');
const EVIDENCE = path.join(PROJECT_ROOT, 'docs', 'ai-gbp-manager', 'evidence');

function envValue(name) {
  const file = path.join(PROJECT_ROOT, '.env');
  if (!fs.existsSync(file)) return undefined;
  const line = fs.readFileSync(file, 'utf8').split(/\r?\n/).find((entry) => entry.startsWith(`${name}=`));
  return line ? line.slice(name.length + 1).trim() : undefined;
}

const BASE = (envValue('PLAYWRIGHT_BASE_URL') || 'https://dev.greplio.com')
  .replace(/\/login\/?$/, '')
  .replace(/\/$/, '');

const CUSTOMER = {
  email: envValue('PLAYWRIGHT_EMAIL'),
  password: envValue('PLAYWRIGHT_PASSWORD'),
};
const QA_CUSTOMER = {
  email: process.env.PHASE2_QA_EMAIL,
  password: process.env.PHASE2_QA_PASSWORD,
  tenant: process.env.PHASE2_QA_TENANT,
  location: process.env.PHASE2_QA_LOCATION,
};
const ADMIN = {
  email: process.env.PHASE2_ADMIN_EMAIL,
  password: process.env.PHASE2_ADMIN_PASSWORD,
};

const VIEWPORTS = [
  ['mobile-390', 390, 844],
  ['desktop-1440', 1440, 1000],
];

function required(condition, message) {
  if (!condition) throw new Error(message);
}

async function login(page, email, password) {
  await page.context().clearCookies();
  await page.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.waitForSelector('input[name="email"]', { state: 'visible', timeout: 30000 });
  await page.locator('input[name="email"]').fill(email);
  await page.locator('input[name="password"]').fill(password);
  await page.locator('form button[type="submit"]').first().click();
  await page.waitForTimeout(3500);
  required(!page.url().includes('/login'), 'Login did not complete.');
}

async function capture(page, name, viewport, url, report) {
  const before = report.consoleErrors.length + report.pageErrors.length;
  const response = await page.goto(url, { waitUntil: 'networkidle', timeout: 60000 }).catch(() => null);
  await page.waitForTimeout(900);

  const overflow = await page.evaluate(() => Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth));
  const csp = await page.evaluate(() => window.__cspViolations || []);
  const status = response?.status() ?? 0;
  const file = path.join(OUT, `phase2-${viewport}-${name}.png`);
  await page.screenshot({ path: file, fullPage: false });

  const entry = {
    name,
    viewport,
    url,
    status,
    overflow,
    csp,
    errors: report.consoleErrors.length + report.pageErrors.length - before,
    screenshot: path.relative(PROJECT_ROOT, file),
  };
  report.pages.push(entry);

  if (status !== 200) report.issues.push(`${name}/${viewport}: HTTP ${status}`);
  if (overflow > 0) report.issues.push(`${name}/${viewport}: overflow ${overflow}px`);
  if (csp.length) report.issues.push(`${name}/${viewport}: CSP ${csp.length}`);
  if (entry.errors) report.issues.push(`${name}/${viewport}: errors ${entry.errors}`);

  return entry;
}

async function main() {
  required(CUSTOMER.email && CUSTOMER.password, 'Preserved customer credentials missing.');
  required(QA_CUSTOMER.email && QA_CUSTOMER.password && QA_CUSTOMER.tenant && QA_CUSTOMER.location, 'Temporary QA customer data missing.');
  required(ADMIN.email && ADMIN.password, 'Temporary admin credentials missing.');

  fs.mkdirSync(OUT, { recursive: true });
  fs.mkdirSync(EVIDENCE, { recursive: true });

  const report = { consoleErrors: [], pageErrors: [], pages: [], issues: [] };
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

  for (const [viewport, width, height] of VIEWPORTS) {
    await page.setViewportSize({ width, height });

    await page.context().clearCookies();
    await capture(page, 'login', viewport, `${BASE}/login`, report);
    await capture(page, 'register', viewport, `${BASE}/register`, report);

    await login(page, CUSTOMER.email, CUSTOMER.password);
    await page.goto(`${BASE}/dashboard`, { waitUntil: 'networkidle', timeout: 60000 });
    const tenantUuid = page.url().match(/\/dashboard\/([0-9a-f-]{36})\//i)?.[1];
    required(tenantUuid, 'Could not resolve the preserved customer tenant.');

    await capture(page, 'welcome', viewport, `${BASE}/dashboard/${tenantUuid}/dashboard`, report);

    const body = (await page.textContent('body')) || '';
    required(body.includes('Welcome to Greplio!'), 'Approved welcome heading missing.');
    required(body.includes("I'm your AI growth manager for Google Business Profile."), 'Approved manager line missing.');
    required(body.includes("I'll help you rank higher on Google, get more genuine reviews and grow your business while you focus on what you do best."), 'Approved value line missing.');
    required(body.includes('Connect Google Business Profile'), 'Primary action missing.');

    const h1Count = await page.locator('h1').count();
    if (h1Count !== 1) report.issues.push(`welcome/${viewport}: expected one h1, found ${h1Count}`);

    const primaryActions = await page.getByRole('button', { name: 'Connect Google Business Profile' }).count();
    if (primaryActions !== 1) report.issues.push(`welcome/${viewport}: expected one primary action, found ${primaryActions}`);

    await capture(page, 'add-location', viewport, `${BASE}/dashboard/${tenantUuid}/onboarding/location`, report);
    const addLocationBody = (await page.textContent('body')) || '';
    required(addLocationBody.includes('Connect Google Business Profile'), 'Connect step missing.');
    required(addLocationBody.includes('bundle.social'), 'Provider transparency copy missing.');
    required(!addLocationBody.includes('Step 1 of 2'), 'Unnecessary step indicator is visible.');
    required(addLocationBody.includes('Finish later'), 'Finish later action missing.');

    await login(page, QA_CUSTOMER.email, QA_CUSTOMER.password);
    await capture(
      page,
      'connect-google',
      viewport,
      `${BASE}/dashboard/${QA_CUSTOMER.tenant}/onboarding/google/${QA_CUSTOMER.location}`,
      report,
    );
    const connectBody = (await page.textContent('body')) || '';
    required(connectBody.includes('Connect Google Business Profile'), 'Connect screen missing.');
    required(connectBody.includes('bundle.social'), 'Provider transparency copy missing.');

    await login(page, ADMIN.email, ADMIN.password);
    await capture(page, 'ai-brain', viewport, `${BASE}/admin/ai-brain`, report);
    const brainBody = (await page.textContent('body')) || '';
    required(brainBody.includes('Communication & engagement'), 'Communication intelligence module missing.');
  }

  await browser.close();

  report.generatedAt = new Date().toISOString();
  report.baseUrl = BASE;
  report.summary = {
    pages: report.pages.length,
    maxOverflow: Math.max(0, ...report.pages.map((entry) => entry.overflow)),
    consoleErrors: report.consoleErrors.length,
    pageErrors: report.pageErrors.length,
  };

  const reportFile = path.join(EVIDENCE, 'phase2-browser-audit.json');
  fs.writeFileSync(reportFile, JSON.stringify(report, null, 2));

  console.log(JSON.stringify({
    report: path.relative(PROJECT_ROOT, reportFile),
    ...report.summary,
    issues: report.issues,
  }, null, 2));

  if (report.issues.length) process.exit(2);
}

main().catch((error) => {
  console.error('PHASE2_BROWSER_AUDIT_FAILED:', String(error.message || error));
  process.exit(1);
});
