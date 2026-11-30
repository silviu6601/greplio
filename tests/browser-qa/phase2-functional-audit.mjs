import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = path.join(ROOT, 'docs', 'ai-gbp-manager', 'screenshots');
const EVIDENCE = path.join(ROOT, 'docs', 'ai-gbp-manager', 'evidence');
const BASE = (process.env.PLAYWRIGHT_BASE_URL || 'http://127.0.0.1:8127').replace(/\/$/, '');

const FIXTURE = JSON.parse(process.env.DESIGN_QA_FUNCTIONAL || '{}');
const required = (condition, message) => {
  if (!condition) throw new Error(message);
};

async function login(page, email, password) {
  await page.context().clearCookies();
  await page.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.locator('input[name="email"]').fill(email);
  await page.locator('input[name="password"]').fill(password);
  await page.locator('form button[type="submit"]').first().click();
  await page.waitForTimeout(2500);
  required(!page.url().includes('/login'), 'Login did not complete.');
}

async function main() {
  required(FIXTURE.email && FIXTURE.password && FIXTURE.tenant, 'Functional QA admin fixture missing.');
  required(FIXTURE.manager?.email && FIXTURE.viewer?.email, 'Manager/viewer fixtures missing.');
  required(FIXTURE.targetUserId && FIXTURE.locations?.manage_access, 'Assignment fixture missing.');

  fs.mkdirSync(OUT, { recursive: true });
  fs.mkdirSync(EVIDENCE, { recursive: true });

  const report = { pages: [], interactions: [], consoleErrors: [], pageErrors: [], issues: [] };
  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  const page = await context.newPage();
  page.on('console', (message) => {
    if (message.type() === 'error') report.consoleErrors.push(message.text().slice(0, 300));
  });
  page.on('pageerror', (error) => report.pageErrors.push(String(error.message || error).slice(0, 300)));

  const dashboard = `${BASE}/dashboard/${FIXTURE.tenant}/dashboard`;
  const capture = async (name) => {
    const file = path.join(OUT, `phase2-functional-${name}.png`);
    const overflow = await page.evaluate(() => Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth));
    await page.screenshot({ path: file, fullPage: false });
    report.pages.push({ name, url: page.url(), overflow, screenshot: path.relative(ROOT, file) });
    if (overflow) report.issues.push(`${name}: horizontal overflow ${overflow}px`);
  };

  await login(page, FIXTURE.email, FIXTURE.password);
  await page.goto(dashboard, { waitUntil: 'networkidle' });
  await capture('admin-1440');

  const accessRow = page.locator('li').filter({ hasText: FIXTURE.locations.manage_access });
  await accessRow.getByRole('button', { name: /Location actions for/ }).click();
  await page.getByRole('menuitem', { name: 'Manage access' }).click();
  await page.waitForURL('**/access', { timeout: 30000 });
  await page.locator('#location-access-user').selectOption(String(FIXTURE.targetUserId));
  await page.locator('#location-access-level').selectOption('viewer');
  await page.getByRole('button', { name: 'Save access' }).click();
  await page.waitForTimeout(800);
  required(((await page.textContent('body')) || '').includes(FIXTURE.targetName), 'Viewer assignment did not render.');
  report.interactions.push({ action: 'assign location viewer', result: 'viewer visible in access list' });

  await page.locator('#location-access-user').selectOption(String(FIXTURE.targetUserId));
  await page.locator('#location-access-level').selectOption('manager');
  await page.getByRole('button', { name: 'Save access' }).click();
  await page.waitForTimeout(800);
  await capture('manage-access-1440');
  report.interactions.push({ action: 'update location access to manager', result: 'manager assignment saved' });

  await page.goto(dashboard, { waitUntil: 'networkidle' });
  const removeRow = page.locator('li').filter({ hasText: FIXTURE.locations.remove });
  await removeRow.getByRole('button', { name: /Location actions for/ }).click();
  await page.getByRole('menuitem', { name: 'Remove location' }).click();
  const removeDialog = page.locator('.fi-modal-window:visible');
  await removeDialog.waitFor({ state: 'visible' });
  const removeText = (await removeDialog.textContent()) || '';
  required(
    removeText.includes('does not delete its public Google Business Profile'),
    'Remove confirmation did not explain the Google profile boundary.',
  );
  await removeDialog.getByText('Cancel', { exact: true }).click();
  await page.waitForTimeout(500);
  required(
    (await page.textContent('body')).includes(FIXTURE.locations.remove),
    'Canceling removal deleted the location.',
  );
  report.interactions.push({ action: 'cancel location removal', result: 'location preserved' });

  await removeRow.getByRole('button', { name: /Location actions for/ }).click();
  await page.getByRole('menuitem', { name: 'Remove location' }).click();
  const removeConfirmDialog = page.locator('.fi-modal-window:visible');
  await removeConfirmDialog.waitFor({ state: 'visible' });
  await removeConfirmDialog.locator('button[type="submit"]').click();
  await page.waitForTimeout(1000);
  required(!(await page.textContent('body')).includes(FIXTURE.locations.remove), 'Location was not removed.');
  report.interactions.push({ action: 'remove location confirmation', result: 'location removed' });

  const disconnectRow = page.locator('li').filter({ hasText: FIXTURE.locations.disconnect });
  await disconnectRow.getByRole('button', { name: /Location actions for/ }).click();
  await page.getByRole('menuitem', { name: 'Disconnect Google' }).click();
  const disconnectDialog = page.locator('.fi-modal-window:visible');
  await disconnectDialog.waitFor({ state: 'visible' });
  await disconnectDialog.locator('button[type="submit"]').click();
  await page.waitForTimeout(1000);
  const disconnectedRow = page.locator('li').filter({ hasText: FIXTURE.locations.disconnect });
  required(((await disconnectedRow.textContent()) || '').includes('Not connected yet'), 'Disconnect state did not render.');
  report.interactions.push({ action: 'disconnect Google', result: 'location retained as not connected' });
  await capture('admin-after-actions-1440');

  await login(page, FIXTURE.manager.email, FIXTURE.manager.password);
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(dashboard, { waitUntil: 'networkidle' });
  const managerBody = (await page.textContent('body')) || '';
  required(managerBody.includes(FIXTURE.locations.manager), 'Manager location missing.');
  required(!managerBody.includes(FIXTURE.locations.viewer), 'Manager saw an unassigned location.');
  required(managerBody.includes('Connect Google'), 'Manager connection action missing.');
  required(!managerBody.includes('Add another location'), 'Manager saw create action without permission.');
  required(!managerBody.includes('Remove location'), 'Manager saw remove action without permission.');
  await capture('manager-390');
  report.interactions.push({ action: 'manager permission view', result: 'assigned location with connection action only' });

  await login(page, FIXTURE.viewer.email, FIXTURE.viewer.password);
  await page.goto(dashboard, { waitUntil: 'networkidle' });
  const viewerBody = (await page.textContent('body')) || '';
  required(viewerBody.includes(FIXTURE.locations.viewer), 'Viewer location missing.');
  required(!viewerBody.includes(FIXTURE.locations.manager), 'Viewer saw an unassigned location.');
  required(!viewerBody.includes('Connect Google'), 'Viewer saw connection action.');
  required(!viewerBody.includes('Manage access'), 'Viewer saw assignment action.');
  required(!viewerBody.includes('Remove location'), 'Viewer saw remove action.');
  await capture('viewer-390');
  report.interactions.push({ action: 'viewer permission view', result: 'read-only assigned location' });

  await browser.close();
  report.summary = {
    pages: report.pages.length,
    interactions: report.interactions.length,
    consoleErrors: report.consoleErrors.length,
    pageErrors: report.pageErrors.length,
    maxOverflow: Math.max(0, ...report.pages.map((entry) => entry.overflow)),
  };

  const reportFile = path.join(EVIDENCE, 'phase2-functional-audit.json');
  fs.writeFileSync(reportFile, JSON.stringify(report, null, 2));
  console.log(JSON.stringify({ report: path.relative(ROOT, reportFile), ...report.summary, issues: report.issues }, null, 2));
  if (report.issues.length || report.consoleErrors.length || report.pageErrors.length) process.exit(2);
}

main().catch((error) => {
  console.error('FUNCTIONAL_AUDIT_FAILED:', String(error.message || error));
  process.exit(1);
});
