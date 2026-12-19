import type { Page } from '@playwright/test';
import fs from 'fs';
import path from 'path';
import { fileURLToPath } from 'url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const projectRoot = path.resolve(__dirname, '..', '..', '..');

export function evidenceDir(): string {
  return (
    process.env.QA_EVIDENCE_DIR ||
    path.join(projectRoot, 'docs/ai-gbp-manager/evidence/qa/2026-12-20-qa-infrastructure')
  );
}

export function screenshotDir(): string {
  return path.join(evidenceDir(), 'screenshots');
}

export async function shot(page: Page, name: string, fullPage = true): Promise<string> {
  const dir = screenshotDir();
  fs.mkdirSync(dir, { recursive: true });
  const filePath = path.join(dir, name);
  await page.screenshot({ path: filePath, fullPage });
  return filePath;
}

export async function saveHtml(page: Page, name: string): Promise<string> {
  const dir = path.join(evidenceDir(), 'html');
  fs.mkdirSync(dir, { recursive: true });
  const filePath = path.join(dir, name);
  fs.writeFileSync(filePath, await page.content());
  return filePath;
}

export interface PageErrors {
  consoleErrors: string[];
  pageErrors: string[];
  failedRequests: string[];
}

export function trackErrors(page: Page): PageErrors {
  const errors: PageErrors = {
    consoleErrors: [],
    pageErrors: [],
    failedRequests: [],
  };

  page.on('console', (message) => {
    if (message.type() === 'error') {
      errors.consoleErrors.push(message.text());
    }
  });
  page.on('pageerror', (error) => {
    errors.pageErrors.push(error.message);
  });
  page.on('requestfailed', (request) => {
    errors.failedRequests.push(`${request.method()} ${request.url()} ${request.failure()?.errorText || ''}`);
  });
  page.on('response', (response) => {
    if (response.status() >= 400) {
      errors.failedRequests.push(`${response.request().method()} ${response.url()} -> ${response.status()}`);
    }
  });

  return errors;
}
