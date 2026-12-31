import { expect, test } from '@playwright/test';
import { evidenceDir, saveHtml, shot, trackErrors } from './helpers/qa.js';

/**
 * Signed-in DEV check of the Competitor Intelligence journey. Opt-in because DEV credentials are
 * loaded from the gitignored .env.playwright and the deployed revision can lag the branch.
 */
const enabled = process.env.QA_GROWTH_042_DEV === '1';
const email = process.env.DEV_EMAIL || '';
const password = process.env.DEV_PASSWORD || '';

async function signIn(page: import('@playwright/test').Page): Promise<void> {
  await page.goto('/login', { waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(1500);
  await page.locator('input[name="email"]').first().fill(email);
  await page.locator('input[name="password"]').first().fill(password);
  await Promise.all([
    page.waitForURL('**/dashboard**', { timeout: 15000 }).catch(() => {}),
    page.locator('form').first().locator('button[type="submit"]').first().click(),
  ]);
  await page.waitForLoadState('networkidle').catch(() => {});
}

test.describe('Growth 04.2 DEV competitor journey', () => {
  test.skip(!enabled, 'Set QA_GROWTH_042_DEV=1 to run the DEV check.');

  test('signed-in dashboard reaches a competitor intelligence page without errors', async ({ page, baseURL }) => {
    const errors = trackErrors(page);
    await signIn(page);

    await page.goto('/dashboard', { waitUntil: 'domcontentloaded' });
    await page.waitForTimeout(1500);
    const locationLink = page.locator('a[href*="/locations/"]').first();
    await expect(locationLink).toBeVisible({ timeout: 30000 });
    await locationLink.click();

    const competitors = page.getByRole('link', { name: /competitor intelligence/i }).first();
    await expect(competitors).toBeVisible({ timeout: 15000 });
    await competitors.click();
    await expect(page.getByRole('heading', { name: /competitor intelligence/i })).toBeVisible({ timeout: 15000 });
    await page.waitForLoadState('networkidle').catch(() => {});
    await shot(page, 'growth-04-2-dev-competitors.png', true);
    await saveHtml(page, 'growth-04-2-dev-competitors.html');

    expect(errors.pageErrors).toEqual([]);
    expect(errors.consoleErrors.filter((line) => !line.includes('dev.greplio.com/fonts') && !line.includes('Failed to load resource'))).toEqual([]);
    await page.close();
  });
});

test.afterAll(() => {
  if (process.env.QA_VERBOSE === '1') {
    console.log(`Growth 04.2 DEV evidence dir: ${evidenceDir()}`);
  }
});
