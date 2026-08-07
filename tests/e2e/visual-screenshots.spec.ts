import { test } from '@playwright/test';
import { authenticate } from './helpers/auth.js';
import { saveScreenshot } from './helpers/screenshot.js';
import { originFromBaseURL } from './helpers/paths.js';

const TENANT_UUID = process.env.PLAYWRIGHT_TENANT_UUID || '49d2c5a6-157a-406a-a547-84cc376fd2c8';

interface PageConfig {
  label: string;
  path: string;
  filename: string;
  known: boolean;
}

const pages: PageConfig[] = [
  {
    label: 'Location SEO Suggestions',
    path: `/dashboard/${TENANT_UUID}/location-seo-suggestions`,
    filename: 'location-seo-suggestions',
    known: true,
  },
  {
    label: 'Reviews & A.I. Replies',
    path: `/dashboard/${TENANT_UUID}/reviews`,
    filename: 'reviews',
    known: true,
  },
  {
    label: 'Reportable Reviews',
    path: `/dashboard/${TENANT_UUID}/reportable-reviews`,
    filename: 'reportable-reviews',
    known: false,
  },
  {
    label: 'QR Review Assets',
    path: `/dashboard/${TENANT_UUID}/qr-review-assets`,
    filename: 'qr-review-assets',
    known: false,
  },
];

test.describe('Visual screenshots', () => {
  for (const { label, path: pagePath, filename, known } of pages) {
    test(`screenshot: ${label}`, async ({ browser, baseURL }) => {
      if (!known) {
        test.skip(true, `Route for "${label}" is not confirmed — skipping.`);
        return;
      }

      const page = await authenticate(browser, baseURL!);
      const origin = originFromBaseURL(baseURL!);
      const url = `${origin}${pagePath}`;

      await page.goto(url, { waitUntil: 'networkidle', timeout: 30000 });

      await page.waitForTimeout(3000);

      // Desktop
      await page.setViewportSize({ width: 1440, height: 1000 });
      await page.waitForTimeout(500);
      await saveScreenshot(page, `${filename}-desktop.png`);

      // Mobile
      await page.setViewportSize({ width: 390, height: 844 });
      await page.waitForTimeout(1000);
      await saveScreenshot(page, `${filename}-mobile.png`);

      await page.close();
    });
  }
});
