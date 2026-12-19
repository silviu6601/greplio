import { expect, test } from '@playwright/test';
import { authenticate } from './helpers/auth.js';
import { evidenceDir, shot, trackErrors } from './helpers/qa.js';

const TENANT_UUID =
  process.env.PLAYWRIGHT_TENANT_UUID || '2da49cf5-129b-4fac-93fb-628e7322a8b1';
const LOCATION_ID = process.env.PLAYWRIGHT_LOCATION_ID || '75';

test.describe('Greplio QA smoke', () => {
  test('public free-business-analysis route loads without page errors', async ({ page, baseURL }) => {
    const errors = trackErrors(page);
    const response = await page.goto('/free-business-analysis', { waitUntil: 'domcontentloaded' });

    expect(response?.status()).toBeLessThan(400);
    await expect(page.locator('body')).not.toBeEmpty();
    await page.waitForLoadState('networkidle').catch(() => {});

    await shot(page, 'public-free-business-analysis.png', false);
    expect(errors.pageErrors).toEqual([]);
  });

  test('authenticated profile page loads and persists after reload', async ({ browser, baseURL }) => {
    const page = await authenticate(browser, baseURL!);
    const errors = trackErrors(page);
    const url = `/dashboard/${TENANT_UUID}/locations/${LOCATION_ID}/profile`;

    const response = await page.goto(url, { waitUntil: 'domcontentloaded' });
    expect(response?.status()).toBeLessThan(400);
    await expect(page.getByRole('heading', { name: /profile growth plan/i })).toBeVisible({
      timeout: 30000,
    });
    await page.waitForLoadState('networkidle').catch(() => {});

    await shot(page, 'profile-growth-plan.png', false);

    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(page.getByRole('heading', { name: /profile growth plan/i })).toBeVisible({
      timeout: 30000,
    });
    await shot(page, 'profile-growth-plan-after-reload.png', false);

    expect(errors.pageErrors).toEqual([]);
    await page.close();
  });

  test('@compat public route renders in cross-browser project', async ({ page }) => {
    await page.goto('/free-business-analysis', { waitUntil: 'domcontentloaded' });
    await expect(page.locator('body')).not.toBeEmpty();
  });
});

test.afterAll(() => {
  // Keep evidence directory discoverable without printing its full path in test output.
  if (process.env.QA_VERBOSE === '1') {
    console.log(`QA evidence dir: ${evidenceDir()}`);
  }
});
