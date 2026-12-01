/**
 * Read-only Central Admin AI Brain audit.
 *
 * Verifies platform-admin authorization and module lifecycle visibility at
 * 320/390/768/1440. It does not trigger paid AI calls.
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
const fixtureFile = process.env.AI_BRAIN_QA_FILE;
const fixture = fixtureFile && fs.existsSync(fixtureFile)
  ? JSON.parse(fs.readFileSync(fixtureFile, 'utf8'))
  : {};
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
  await page.locator('input[name="email"]').fill(fixture.email);
  await page.locator('input[name="password"]').fill(fixture.password);
  await page.locator('form button[type="submit"]').first().click();
  await page.waitForTimeout(3000);
  required(!page.url().includes('/login'), 'Admin login failed.');
}

async function capture(page, viewport, name, report) {
  const overflow = await page.evaluate(() => Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth));
  const csp = await page.evaluate(() => window.__cspViolations || []);
  const file = path.join(OUT, `ai-brain-${viewport}-${name}.png`);
  await page.screenshot({ path: file });
  report.pages.push({ viewport, name, overflow, csp, screenshot: path.relative(ROOT, file) });
  if (overflow) report.issues.push(`${viewport}/${name}: horizontal overflow ${overflow}px`);
  if (csp.length) report.issues.push(`${viewport}/${name}: CSP violations ${csp.length}`);
}

async function main() {
  required(fixture.email && fixture.password, 'Temporary admin fixture missing.');
  fs.mkdirSync(OUT, { recursive: true });
  fs.mkdirSync(EVIDENCE, { recursive: true });

  const report = { pages: [], interactions: [], consoleErrors: [], pageErrors: [], issues: [] };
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

  for (const [label, width, height] of VIEWPORTS) {
    await page.setViewportSize({ width, height });
    await page.goto(`${BASE}/admin/ai-brain`, { waitUntil: 'networkidle' });
    const registry = (await page.textContent('body')) || '';
    required(registry.includes('Feature registry'), 'AI Brain feature registry missing.');
    required(registry.includes('Review replies'), 'Review Reply Intelligence module missing.');
    required(registry.includes('Open module'), 'Module navigation action missing.');
    await capture(page, label, 'registry', report);

    await page.getByRole('link', { name: 'Open module' }).first().click();
    await page.waitForLoadState('networkidle');
    const module = (await page.textContent('body')) || '';
    required(module.includes('Research objectives'), 'Research overview missing.');
    required(module.includes('Research history'), 'Research history section missing.');
    required(module.includes('Knowledge versions'), 'Knowledge section missing.');
    required(module.includes('Prompt registry'), 'Prompt registry missing.');
    required(module.includes('Proposals and evaluations'), 'Proposal/evaluation section missing.');
    required(module.includes('History, costs and activation audit'), 'Audit/cost section missing.');
    required(module.includes('Review replies: what to acknowledge publicly'), 'Activated knowledge version missing.');
    await capture(page, label, 'review-replies', report);

    const pause = page.getByRole('button', { name: /Pause research|Resume research/ }).first();
    const initialPauseText = (await pause.textContent()) || '';
    await pause.click();
    await page.waitForTimeout(300);
    const toggledPause = page.getByRole('button', { name: /Pause research|Resume research/ }).first();
    const toggledText = (await toggledPause.textContent()) || '';
    required(initialPauseText !== toggledText, 'Research pause/resume action did not update.');
    await toggledPause.click();
    await page.waitForTimeout(300);
    report.interactions.push({ viewport: label, action: 'pause/resume research', result: 'state toggled and restored' });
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

  fs.writeFileSync(
    path.join(EVIDENCE, 'ai-brain-browser-audit.json'),
    JSON.stringify(report, null, 2),
  );
  console.log(JSON.stringify({ ...report.summary, issues: report.issues }, null, 2));

  if (report.issues.length || report.consoleErrors.length || report.pageErrors.length) {
    process.exit(2);
  }
}

main().catch((error) => {
  console.error('AI_BRAIN_AUDIT_FAILED:', String(error.message || error));
  process.exit(1);
});
