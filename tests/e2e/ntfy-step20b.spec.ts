import { test, type ConsoleMessage, type Page, type Response } from '@playwright/test';
import fs from 'fs';
import { authenticate } from './helpers/auth.js';
import { originFromBaseURL } from './helpers/paths.js';

const TENANT_UUID = process.env.PLAYWRIGHT_TENANT_UUID || '49d2c5a6-157a-406a-a547-84cc376fd2c8';
const CREDS_PATH = process.env.NTFY_PILOT_CREDS_PATH || '/tmp/greplio-ntfy-pilot-creds.json';

test.describe('Step 20B Mobile App notifications UI', () => {
  test('Notification Preferences setup, test, dashboard and delivery history render cleanly', async ({ browser, baseURL }) => {
    const page = await authenticate(browser, baseURL!);
    const origin = originFromBaseURL(baseURL!);
    const errors: string[] = [];
    const fiveHundreds: string[] = [];

    page.on('console', (message: ConsoleMessage) => {
      if (message.type() === 'error') {
        errors.push(message.text());
      }
    });
    page.on('pageerror', (error) => errors.push(String(error)));
    page.on('response', (response: Response) => {
      if (response.status() >= 500) {
        fiveHundreds.push(response.status() + ' ' + response.url());
      }
    });

    const preferencesUrl = `${origin}/dashboard/${TENANT_UUID}/alert-notification-preferences`;
    await page.goto(preferencesUrl, { waitUntil: 'networkidle', timeout: 45000 });

    await page.locator('[data-mobile-app-guide]').waitFor({ state: 'visible', timeout: 20000 });
    const status = page.locator('#greplio-mobile-status');
    await test.expect(status).not.toHaveText('Checking connection…', { timeout: 20000 });

    const setup = page.locator('#greplio-mobile-setup');
    const reset = page.locator('#greplio-mobile-reset');
    await test.expect(status).not.toBeEmpty();

    if (await reset.isVisible()) {
      page.once('dialog', (dialog) => dialog.accept());
      await reset.click();
      await page.locator('#greplio-mobile-setup-details:not(.hidden)').waitFor({ state: 'visible', timeout: 15000 });
    } else {
      await setup.click();
      await page.locator('#greplio-mobile-setup-details:not(.hidden)').waitFor({ state: 'visible', timeout: 15000 });
    }

    const credentials = {
      username: (await page.locator('#greplio-mobile-username').textContent())?.trim() ?? '',
      password: (await page.locator('#greplio-mobile-password').textContent())?.trim() ?? '',
      topic: (await page.locator('#greplio-mobile-topic').textContent())?.trim() ?? '',
    };
    if (!credentials.username || !credentials.password || !credentials.topic) {
      throw new Error('Setup credentials were not shown.');
    }
    fs.writeFileSync(CREDS_PATH, JSON.stringify(credentials, null, 2), { mode: 0o600 });

    const testButton = page.locator('#greplio-mobile-test');
    await testButton.waitFor({ state: 'visible', timeout: 10000 });
    await testButton.click();
    await test.expect(status).toContainText('Test message sent', { timeout: 20000 });

    await page.waitForTimeout(500);
    await test.expect(errors).toEqual([]);
    await test.expect(fiveHundreds).toEqual([]);

    await page.reload({ waitUntil: 'networkidle' });
    const bodyAfterReload = await page.locator('body').innerText();
    if (bodyAfterReload.includes(credentials.password) || bodyAfterReload.includes(credentials.topic)) {
      throw new Error('One-time credential material leaked into HTML after reload.');
    }

    const dashboardUrl = `${origin}/dashboard/${TENANT_UUID}`;
    await page.goto(dashboardUrl, { waitUntil: 'networkidle', timeout: 45000 });
    await page.locator('body').waitFor();
    await test.expect(errors).toEqual([]);
    await test.expect(fiveHundreds).toEqual([]);

    const deliveriesUrl = `${origin}/dashboard/${TENANT_UUID}/alert-notification-deliveries`;
    await page.goto(deliveriesUrl, { waitUntil: 'networkidle', timeout: 45000 });
    await page.locator('body').waitFor();
    await test.expect(errors).toEqual([]);
    await test.expect(fiveHundreds).toEqual([]);

    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(preferencesUrl, { waitUntil: 'networkidle', timeout: 45000 });
    await page.locator('[data-mobile-app-guide]').waitFor({ state: 'visible', timeout: 20000 });
    const mobileText = await page.locator('[data-mobile-app-guide]').innerText();
    if (!/mobile app notifications/i.test(mobileText) || !/Send test notification/i.test(mobileText)) {
      throw new Error('Mobile App section is not readable on a 390px viewport.');
    }
    await test.expect(errors).toEqual([]);
    await test.expect(fiveHundreds).toEqual([]);

    await page.close();
  });
});
