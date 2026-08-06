import { test } from '@playwright/test';
import { authenticate } from './helpers/auth.js';
import { saveScreenshot } from './helpers/screenshot.js';

const TENANT_UUID = process.env.PLAYWRIGHT_TENANT_UUID || '49d2c5a6-157a-406a-a547-84cc376fd2c8';

test.describe('Location SEO suggestions UI', () => {
  test('Location SEO row action menu is flat and usable', async ({ browser, baseURL }) => {
    const page = await authenticate(browser, baseURL!);
    const url = `${baseURL}/dashboard/${TENANT_UUID}/location-seo-suggestions`;

    await page.goto(url, { waitUntil: 'networkidle' });

    await page.waitForURL(`**/dashboard/${TENANT_UUID}/location-seo-suggestions**`, { timeout: 15000 });

    // Wait for page heading
    await page.getByRole('heading', { name: /Location SEO Suggestions/i }).waitFor({ timeout: 10000 });

    // Take list screenshot
    await saveScreenshot(page, 'location-seo-list.png');

    // Open first row action menu
    const firstRowAction = page.locator('table tbody tr').first().locator('button[aria-haspopup="menu"]').first();
    await firstRowAction.waitFor({ state: 'visible', timeout: 10000 });
    await firstRowAction.click();

    // Wait for dropdown menu to appear
    await page.waitForSelector('[role="menu"]', { timeout: 5000 });

    // Take menu screenshot
    await saveScreenshot(page, 'location-seo-menu-open.png');

    // Validate flat menu: exactly one visible action per label
    const menu = page.locator('[role="menu"]').first();

    await test.step('menu has expected actions', async () => {
      const viewPlan = menu.getByRole('menuitem', { name: /View action plan/i });
      await test.expect(viewPlan).toHaveCount(1);

      const markPlanned = menu.getByRole('menuitem', { name: /Mark Planned/i });
      await test.expect(markPlanned).toHaveCount(1);

      const markCompleted = menu.getByRole('menuitem', { name: /Mark Completed/i });
      await test.expect(markCompleted).toHaveCount(1);

      const dismiss = menu.getByRole('menuitem', { name: /Dismiss/i });
      await test.expect(dismiss).toHaveCount(1);

      const regenerate = menu.getByRole('menuitem', { name: /Regenerate/i });
      await test.expect(regenerate).toHaveCount(1);

      const openLocation = menu.getByRole('menuitem', { name: /Open Location/i });
      await test.expect(openLocation).toHaveCount(1);

      const deleteArchive = menu.getByRole('menuitem', { name: /Delete\/archive/i });
      await test.expect(deleteArchive.count()).resolves.toBeLessThanOrEqual(1);
    });

    await test.step('no nested menu inside open menu', async () => {
      // There should be no nested kebab/action trigger visible inside the menu
      const nestedTriggers = menu.locator('button[aria-haspopup="menu"]');
      await test.expect(nestedTriggers).toHaveCount(0);

      // Only one menu panel should be open
      const allMenus = page.locator('[role="menu"]');
      await test.expect(allMenus).toHaveCount(1);
    });

    // Click "View action plan" to open modal
    await menu.getByRole('menuitem', { name: /View action plan/i }).click();

    // Wait for the modal dialog
    await page.waitForSelector('[role="dialog"]', { timeout: 5000 });

    await saveScreenshot(page, 'location-seo-action-plan-modal.png');

    // Close modal
    await page.getByRole('button', { name: /Close/i }).click();
    await page.waitForSelector('[role="dialog"]', { state: 'detached', timeout: 5000 }).catch(() => {});

    // Mobile viewport
    await page.setViewportSize({ width: 390, height: 844 });
    await page.waitForTimeout(1000);
    await saveScreenshot(page, 'location-seo-mobile.png');

    await page.close();
  });
});
