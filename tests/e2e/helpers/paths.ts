import path from 'path';
import { fileURLToPath } from 'url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const PROJECT_ROOT = path.resolve(__dirname, '..', '..', '..');

export function screenshotDir(): string {
  return (
    process.env.PLAYWRIGHT_SCREENSHOT_DIR ||
    path.join(PROJECT_ROOT, 'storage/app/greplio/exports/playwright-screenshots')
  );
}

export function storageStatePath(): string {
  return (
    process.env.PLAYWRIGHT_STORAGE_STATE ||
    path.join(PROJECT_ROOT, 'storage/app/greplio/exports/playwright-auth-state.json')
  );
}

export function runScreenshotDir(): string {
  const now = new Date();
  const stamp = now.toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '');
  const dir = path.join(screenshotDir(), stamp);
  return dir;
}

export function originFromBaseURL(baseURL: string): string {
  try {
    const parsed = new URL(baseURL);
    return parsed.origin;
  } catch {
    return baseURL.replace(/\/+$/, '');
  }
}
