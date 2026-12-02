import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const URL_UNDER_TEST = process.env.ADAPTIVE_REVIEW_URL;
const OUT = process.env.PROFILE_AUDIT_SCREENSHOT_DIR || path.join(ROOT, 'docs', 'ai-gbp-manager', 'screenshots');
const EVIDENCE = process.env.PROFILE_AUDIT_BROWSER_EVIDENCE || path.join(ROOT, 'docs', 'ai-gbp-manager', 'evidence', 'profile-audit-adaptive-browser.json');
const VIEWPORTS = [['320', 320, 720], ['390', 390, 844], ['768', 768, 1024], ['1440', 1440, 1000]];

const required = (condition, message) => {
  if (!condition) throw new Error(message);
};

async function contextFor(browser, viewport, audit) {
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
  const overflow = await page.evaluate(() => Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth));
  const csp = await page.evaluate(() => window.__cspViolations || []);
  const file = path.join(OUT, `profile-review-${viewport}-${name}.png`);
  await page.screenshot({ path: file, fullPage: false });
  audit.pages.push({ viewport, name, overflow, csp, screenshot: file });

  if (overflow > 0) audit.issues.push(`${viewport}/${name}: horizontal overflow ${overflow}px`);
  if (csp.length > 0) audit.issues.push(`${viewport}/${name}: CSP violations ${csp.length}`);
}

async function main() {
  required(URL_UNDER_TEST, 'ADAPTIVE_REVIEW_URL is required.');
  fs.mkdirSync(OUT, { recursive: true });
  fs.mkdirSync(path.dirname(EVIDENCE), { recursive: true });
  const audit = { pages: [], interactions: [], consoleErrors: [], pageErrors: [], issues: [] };
  const browser = await chromium.launch({ headless: true });

  for (const viewport of VIEWPORTS) {
    const { context, page } = await contextFor(browser, viewport, audit);
    const response = await page.goto(URL_UNDER_TEST, { waitUntil: 'networkidle' });
    required(response?.ok(), `Review page failed at ${viewport[0]}px.`);
    const body = (await page.textContent('body')) || '';
    required(body.includes('Improve the business description'), `Description item missing at ${viewport[0]}px.`);
    required(body.includes('Wheelchair-accessible entrance'), `Attribute item missing at ${viewport[0]}px.`);
    required(body.includes('Opening hours'), `Hours item missing at ${viewport[0]}px.`);
    required((await page.locator('input[type="radio"]:checked').count()) === 0, `A decision was preselected at ${viewport[0]}px.`);
    await capture(page, viewport[0], 'adaptive-review', audit);
    await context.close();
  }

  const { context, page } = await contextFor(browser, ['390', 390, 844], audit);
  await page.goto(URL_UNDER_TEST, { waitUntil: 'networkidle' });
  await page.locator('input[type="radio"]').nth(0).check();
  await page.locator('input[type="radio"]').nth(4).check();
  await page.getByRole('button', { name: 'Save and return later' }).click();
  await page.waitForLoadState('networkidle');
  required(((await page.textContent('body')) || '').includes('I saved your progress'), 'Progress confirmation is missing.');
  required((await page.locator('input[type="radio"]:checked').count()) === 2, 'Saved decisions were not restored.');
  await capture(page, '390', 'adaptive-review-progress', audit);

  await page.locator('input[type="radio"]').nth(9).check();
  await page.getByRole('button', { name: 'Submit my decisions' }).click();
  await page.waitForLoadState('networkidle');
  required(((await page.textContent('body')) || '').includes('saved your decisions'), 'Confirmation is missing after submission.');
  await capture(page, '390', 'adaptive-review-completed', audit);
  audit.interactions.push({
    viewport: '390',
    action: 'approve one description, answer accessibility no, save progress, resume, and defer hours',
    result: 'progress restored; final confirmation shown',
  });
  await context.close();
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
  console.error('ADAPTIVE_PROFILE_REVIEW_BROWSER_FAILED:', String(error.message || error));
  process.exit(1);
});
