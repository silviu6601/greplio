import { expect, test } from '@playwright/test';
import { authenticate } from './helpers/auth.js';
import { evidenceDir, saveHtml, shot, trackErrors } from './helpers/qa.js';

/**
 * Competitor Gap Intelligence on the retained-data QA workspace. This test is opt-in because the
 * QA location is provisioned separately from a fresh test database.
 */
const tenantUuid = process.env.GROWTH_04_2_TENANT_UUID || '';
const locationId = process.env.GROWTH_04_2_LOCATION_ID || '';
const enabled = tenantUuid !== '' && locationId !== '' && process.env.QA_GROWTH_042 === '1';

test.describe('Growth 04.2 competitor gap intelligence', () => {
  test.skip(!enabled, 'Set QA_GROWTH_042=1 and the QA tenant/location to run this check.');

  test('competitor gaps render at 1440 and 390 without page errors', async ({ browser, baseURL }) => {
    const page = await authenticate(browser, baseURL!);
    const errors = trackErrors(page);

    for (const [width, height] of [[1440, 1000], [390, 844]]) {
      await page.setViewportSize({ width, height });
      const response = await page.goto(`/dashboard/${tenantUuid}/locations/${locationId}/competitors`, {
        waitUntil: 'domcontentloaded',
      });
      expect(response?.status()).toBeLessThan(400);
      await expect(page.getByText('Where competitors are stronger')).toBeVisible({ timeout: 30000 });
      await page.waitForLoadState('networkidle').catch(() => {});
      await shot(page, `growth-04-2-competitors-${width}.png`, true);
      if (width === 1440) {
        await saveHtml(page, 'growth-04-2-competitors.html');
      }
    }

    expect(errors.pageErrors).toEqual([]);
    expect(errors.consoleErrors.filter((line) => !line.includes('dev.greplio.com/fonts') && !line.includes('Failed to load resource'))).toEqual([]);
    await page.close();
  });
});

test.afterAll(() => {
  if (process.env.QA_VERBOSE === '1') {
    console.log(`Growth 04.2 evidence dir: ${evidenceDir()}`);
  }
});
