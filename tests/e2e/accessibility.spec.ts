import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import fs from 'fs';
import path from 'path';
import { authenticate } from './helpers/auth.js';
import { evidenceDir } from './helpers/qa.js';

const TENANT_UUID =
  process.env.PLAYWRIGHT_TENANT_UUID || '2da49cf5-129b-4fac-93fb-628e7322a8b1';
const LOCATION_ID = process.env.PLAYWRIGHT_LOCATION_ID || '75';

async function scanAndSave(page: import('@playwright/test').Page, name: string) {
  const results = await new AxeBuilder({ page })
    .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
    .analyze();

  const dir = path.join(evidenceDir(), 'accessibility');
  fs.mkdirSync(dir, { recursive: true });
  fs.writeFileSync(path.join(dir, `${name}.json`), `${JSON.stringify(results, null, 2)}\n`);

  const critical = results.violations.filter((violation) => violation.impact === 'critical');
  console.log(
    `${name}: ${results.violations.length} violation(s), ${critical.length} critical, ${results.passes.length} pass(es)`,
  );

  expect(critical).toEqual([]);
  return results;
}

test.describe('Greplio accessibility', () => {
  test('public free-business-analysis has no critical axe violations', async ({ page }) => {
    await page.goto('/free-business-analysis', { waitUntil: 'domcontentloaded' });
    await page.waitForLoadState('networkidle').catch(() => {});
    await scanAndSave(page, 'public-free-business-analysis');
  });

  test('authenticated profile page has no critical axe violations', async ({ browser, baseURL }) => {
    const page = await authenticate(browser, baseURL!);
    await page.goto(`/dashboard/${TENANT_UUID}/locations/${LOCATION_ID}/profile`, {
      waitUntil: 'domcontentloaded',
    });
    await page.getByRole('heading', { name: /profile growth plan/i }).waitFor({ timeout: 30000 });
    await scanAndSave(page, 'authenticated-profile');
    await page.close();
  });
});
