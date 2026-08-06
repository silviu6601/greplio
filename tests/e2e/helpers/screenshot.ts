import { type Page } from '@playwright/test';
import fs from 'fs';
import { runScreenshotDir } from './paths.js';

export async function saveScreenshot(
  page: Page,
  name: string,
  fullPage = true,
): Promise<string> {
  const dir = runScreenshotDir();
  if (!fs.existsSync(dir)) {
    fs.mkdirSync(dir, { recursive: true });
  }

  const filePath = `${dir}/${name}`;
  await page.screenshot({ path: filePath, fullPage });
  return filePath;
}
