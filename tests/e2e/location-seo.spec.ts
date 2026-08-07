import { test } from '@playwright/test';
import { authenticate } from './helpers/auth.js';
import { saveScreenshot } from './helpers/screenshot.js';
import { originFromBaseURL } from './helpers/paths.js';

const TENANT_UUID = process.env.PLAYWRIGHT_TENANT_UUID || '49d2c5a6-157a-406a-a547-84cc376fd2c8';

test.describe('Location SEO suggestions UI', () => {
  test('Location SEO row action menu is flat and usable', async ({ browser, baseURL }) => {
    const page = await authenticate(browser, baseURL!);
    const origin = originFromBaseURL(baseURL!);
    const url = `${origin}/dashboard/${TENANT_UUID}/location-seo-suggestions`;

    await page.goto(url, { waitUntil: 'networkidle', timeout: 30000 });

    // Wait for page heading
    await page.getByRole('heading', { name: /Location SEO Suggestions/i }).waitFor({ timeout: 15000 });

    // Take list screenshot
    await saveScreenshot(page, 'location-seo-list.png');

    // Open first row action menu
    const firstRowAction = page.locator('table tbody tr').first().getByRole('button', { name: /Actions/i });
    await firstRowAction.waitFor({ state: 'visible', timeout: 10000 });
    await firstRowAction.click();

    // Wait for dropdown to appear
    await page.waitForTimeout(1500);

    // Take menu screenshot
    await saveScreenshot(page, 'location-seo-menu-open.png');

    // Validate flat menu actions
    await test.step('menu has expected actions', async () => {
      await test.expect(page.getByRole('button', { name: /View action plan/i })).toHaveCount(1);
      await test.expect(page.getByRole('button', { name: /Mark Planned/i })).toHaveCount(1);
      await test.expect(page.getByRole('button', { name: /Mark Completed/i })).toHaveCount(1);
      await test.expect(page.getByRole('button', { name: /Dismiss/i })).toHaveCount(1);
      await test.expect(page.getByRole('button', { name: /Regenerate/i })).toHaveCount(1);
      await test.expect(page.getByRole('link', { name: /Open Location/i })).toHaveCount(1);
    });

    // Click "View action plan" to open modal
    await page.getByRole('button', { name: /View action plan/i }).dispatchEvent('click');
    await page.waitForTimeout(1500);

    await saveScreenshot(page, 'location-seo-action-plan-modal.png');

    // Close modal
    await page.getByRole('button', { name: 'Close' }).last().dispatchEvent('click');
    await page.waitForTimeout(500);

    // Mobile viewport
    await page.setViewportSize({ width: 390, height: 844 });
    await page.waitForTimeout(1000);
    await saveScreenshot(page, 'location-seo-mobile.png');

    await page.close();
  });
});
