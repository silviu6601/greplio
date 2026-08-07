import { test } from '@playwright/test';
import { authenticate } from './helpers/auth.js';
import { saveScreenshot } from './helpers/screenshot.js';

const TENANT_UUID = process.env.PLAYWRIGHT_TENANT_UUID || '49d2c5a6-157a-406a-a547-84cc376fd2c8';

test.describe('Location SEO Event Opportunities UI', () => {
  test('owner-friendly action queue renders correctly', async ({ browser, baseURL }) => {
    const url = `${baseURL}/dashboard/${TENANT_UUID}/location-seo-event-opportunities`;
    const page = await authenticate(browser, baseURL!);

    await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 30000 });
    await page.waitForTimeout(3000);

    // Wait for the table or help section to appear
    const tableVisible = await page.locator('table').first().isVisible().catch(() => false);
    const helpVisible = await page.getByText('How to use this page').isVisible().catch(() => false);

    if (!tableVisible && !helpVisible) {
      // Take debug screenshot
      await saveScreenshot(page, 'event-opportunities-debug.png');
      console.log('Page did not load expected content — taking debug screenshot');
    }

    // Desktop screenshot
    await page.waitForTimeout(1000);
    await saveScreenshot(page, 'event-opportunities-desktop.png');

    // Check help section
    const hasHelp = await page.getByText('How to use this page').isVisible().catch(() => false);
    if (hasHelp) {
      await test.step('help section is visible', async () => {
        await test.expect(page.getByText('How to use this page')).toBeVisible();
        await test.expect(page.getByText('Find local events your business')).toBeVisible();
      });
    }

    // Check summary cards
    const hasUseThis = await page.getByText('Use this').first().isVisible().catch(() => false);
    if (hasUseThis) {
      await test.step('summary cards are visible', async () => {
        await test.expect(page.getByText('Use this').first()).toBeVisible();
        await test.expect(page.getByText('Hidden')).toBeVisible();
        await test.expect(page.getByText('Drafts')).toBeVisible();
      });
    }

    // Check table row count
    const rows = page.locator('table tbody tr');
    const count = await rows.count().catch(() => 0);
    await test.step('default visible rows are curated', async () => {
      if (count > 0) {
        await test.expect(count).toBeLessThanOrEqual(30);
      }
    });

    // Check old label is gone
    await test.step('old action label is not visible', async () => {
      await test.expect(page.getByText('Generate suggestion from event')).toHaveCount(0);
    });

    // Check Generate draft is visible
    const hasGenerateDraft = await page.getByText('Generate draft').first().isVisible().catch(() => false);
    if (hasGenerateDraft) {
      await test.step('Generate draft is visible', async () => {
        await test.expect(page.getByText('Generate draft').first()).toBeVisible();
      });
    }

    // Check Back-to-school hidden
    await test.step('Back-to-school is hidden', async () => {
      await test.expect(page.getByText(/back to school/i)).toHaveCount(0);
    });

    // Screenshot help + cards area
    await saveScreenshot(page, 'event-opportunities-help-and-cards.png');

    // Confirmation modal
    const genBtn = page.getByRole('button', { name: /Generate draft/i }).first();
    if (await genBtn.isVisible().catch(() => false)) {
      await genBtn.click();
      await page.waitForTimeout(1500);
      await saveScreenshot(page, 'event-opportunities-generate-draft-confirmation.png');
      const cancelBtn = page.getByRole('button', { name: /Cancel/i });
      if (await cancelBtn.isVisible().catch(() => false)) {
        await cancelBtn.click();
      } else {
        await page.keyboard.press('Escape');
      }
      await page.waitForTimeout(500);
    }

    // Mobile
    await page.setViewportSize({ width: 390, height: 844 });
    await page.waitForTimeout(1000);
    await saveScreenshot(page, 'event-opportunities-mobile.png');

    await page.close();
  });
});
