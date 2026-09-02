import { test, type ConsoleMessage, type Page, type Response } from '@playwright/test';
import { authenticate } from './helpers/auth.js';
import { originFromBaseURL } from './helpers/paths.js';

const TENANT_UUID = process.env.PLAYWRIGHT_TENANT_UUID || '49d2c5a6-157a-406a-a547-84cc376fd2c8';

test.describe('Step 20C visual settings and post image UI', () => {
  test('Brand Voice visuals, Location visuals and Google Post photo controls render cleanly', async ({ browser, baseURL }) => {
    const page = await authenticate(browser, baseURL!);
    const origin = originFromBaseURL(baseURL!);
    const errors: string[] = [];
    const serverErrors: string[] = [];

    page.on('console', (message: ConsoleMessage) => {
      if (message.type() === 'error') {
        errors.push(message.text());
      }
    });
    page.on('pageerror', (error) => errors.push(String(error)));
    page.on('response', (response: Response) => {
      if (response.status() >= 500) {
        serverErrors.push(response.status() + ' ' + response.url());
      }
    });

    // Brand Voice & Visuals edit page
    await page.goto(`${origin}/dashboard/${TENANT_UUID}/brand-voice-settings/1/edit`, { waitUntil: 'networkidle', timeout: 45000 });
    await page.getByRole('heading', { name: /Brand Voice/i }).first().waitFor({ timeout: 15000 });
    const edit = page.locator('a[href*="/edit"]').first();
    if (await edit.count()) {
      await edit.click();
      await page.waitForLoadState('networkidle');
    }
    await page.locator('body').waitFor();
    const brandBody = await page.locator('body').innerText();
    if (!/Visuals & images/i.test(brandBody) && !/Visuals/i.test(brandBody)) {
      throw new Error('Visuals & images section not found on Brand Voice page.');
    }

    // Location edit page with visuals override + location images
    await page.goto(`${origin}/dashboard/${TENANT_UUID}/locations/b9a84173-03f7-462b-91b0-e3c6230eb875/edit`, { waitUntil: 'networkidle', timeout: 45000 });
    await page.locator('body').waitFor();
    const locationBody = await page.locator('body').innerText();
    if (!/Visuals & location images/i.test(locationBody)) {
      throw new Error('Location visuals section not found.');
    }

    // Google Post editor photo controls
    await page.goto(`${origin}/dashboard/${TENANT_UUID}/google-posts/13/edit`, { waitUntil: 'networkidle', timeout: 45000 });
    await page.locator('body').waitFor();
    const postBody = await page.locator('body').innerText();
    if (!/Upload photo/i.test(postBody) && !/Photo/i.test(postBody)) {
      throw new Error('Google Post photo section not found.');
    }

    await test.expect(errors).toEqual([]);
    await test.expect(serverErrors).toEqual([]);

    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(`${origin}/dashboard/${TENANT_UUID}/brand-voice-settings/1/edit`, { waitUntil: 'networkidle', timeout: 45000 });
    await page.locator('body').waitFor();
    const mobileBody = await page.locator('body').innerText();
    if (!/Visuals/i.test(mobileBody)) {
      throw new Error('Visuals section not readable at 390px.');
    }
    await test.expect(errors).toEqual([]);
    await test.expect(serverErrors).toEqual([]);

    await page.close();
  });
});
