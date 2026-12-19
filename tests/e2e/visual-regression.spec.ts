import { expect, test } from '@playwright/test';
import { authenticate } from './helpers/auth.js';
import { saveHtml, shot } from './helpers/qa.js';

const TENANT_UUID =
  process.env.PLAYWRIGHT_TENANT_UUID || '2da49cf5-129b-4fac-93fb-628e7322a8b1';
const LOCATION_ID = process.env.PLAYWRIGHT_LOCATION_ID || '75';

function projectName() {
  return test.info().project.name.replace(/-/g, '_');
}

async function captureHtml(page: import('@playwright/test').Page, name: string) {
  if (test.info().project.name === 'desktop-chromium') {
    await saveHtml(page, name);
  }
}

test.describe('Greplio visual regression', () => {
  test('public audit opening renders consistently', async ({ page }) => {
    await page.goto('/free-business-analysis', { waitUntil: 'domcontentloaded' });
    await page.waitForLoadState('networkidle').catch(() => {});
    await expect(page).toHaveScreenshot('public-audit-opening.png', { fullPage: true });
    await shot(page, `${projectName()}-public-audit-opening.png`, true);
    await captureHtml(page, 'public-audit-opening.html');
  });

  test('authenticated profile growth plan renders consistently', async ({ browser, baseURL }) => {
    const page = await authenticate(browser, baseURL!);
    await page.goto(`/dashboard/${TENANT_UUID}/locations/${LOCATION_ID}/profile`, {
      waitUntil: 'domcontentloaded',
    });
    await page.getByRole('heading', { name: /profile growth plan/i }).waitFor({ timeout: 30000 });
    await page.waitForLoadState('networkidle').catch(() => {});
    await expect(page).toHaveScreenshot('profile-growth-plan.png', { fullPage: true });
    await shot(page, `${projectName()}-profile-growth-plan.png`, true);
    await captureHtml(page, 'profile-growth-plan.html');
    await page.close();
  });

  test('content manager renders consistently', async ({ browser, baseURL }) => {
    const page = await authenticate(browser, baseURL!);
    await page.goto(`/dashboard/${TENANT_UUID}/locations/${LOCATION_ID}/content`, {
      waitUntil: 'domcontentloaded',
    });
    await page.getByRole('heading', { name: /content manager/i }).first().waitFor({ timeout: 30000 });
    await page.waitForLoadState('networkidle').catch(() => {});
    await expect(page).toHaveScreenshot('content-manager.png', { fullPage: true });
    await shot(page, `${projectName()}-content-manager.png`, true);
    await captureHtml(page, 'content-manager.html');
    await page.close();
  });
});
