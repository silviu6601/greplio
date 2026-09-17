// Step 27A.1 — live verification of the authenticated reportability forensic
// archive download.
//
// 1. Authenticated tenant admin downloads the archive and the SHA-256 matches.
// 2. Anonymous access is denied.
// 3. A tenant the user does not belong to is denied.
// Read-only: the script never writes to the application.
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright-core';
import { AUTH_STATE_PATH, PROJECT_ROOT } from './common.mjs';

const BASE = 'https://dev.greplio.com';
const TARGET_TENANT = '49d2c5a6-157a-406a-a547-84cc376fd2c8';
const FOREIGN_TENANT = '9f9cb521-cedc-375c-8768-ba7799c1f8c9';
const ARCHIVE_NAME = 'greplio-reportability-step27a1.zip';
const ARCHIVE_PATH = path.join(PROJECT_ROOT, 'storage/app/greplio/reportability-intelligence/private', ARCHIVE_NAME);

const localSha = crypto.createHash('sha256').update(fs.readFileSync(ARCHIVE_PATH)).digest('hex');
const localSize = fs.statSync(ARCHIVE_PATH).size;

const result = {
  archive_sha256_local: localSha,
  archive_size_local: localSize,
  target_user_download: 'FAIL',
  downloaded_filename: null,
  downloaded_sha256: null,
  downloaded_size: null,
  downloaded_sha256_match: 'NO',
  anonymous_download: 'FAIL',
  anonymous_status: null,
  wrong_tenant_download: 'FAIL',
  wrong_tenant_status: null,
};

const browser = await chromium.launch({ headless: true });

// 1. Authenticated target user
const authContext = await browser.newContext({ storageState: AUTH_STATE_PATH, acceptDownloads: true });
const page = await authContext.newPage();
await page.goto(`${BASE}/dashboard/${TARGET_TENANT}/reviews`, { waitUntil: 'domcontentloaded' });
await page.waitForTimeout(2500);

try {
  const downloadPromise = page.waitForEvent('download', { timeout: 60000 });
  await page
    .goto(`${BASE}/dashboard/${TARGET_TENANT}/reportability-archive`, { waitUntil: 'domcontentloaded' })
    .catch(() => {});
  const download = await downloadPromise;
  const filePath = await download.path();
  const buffer = fs.readFileSync(filePath);
  const sha = crypto.createHash('sha256').update(buffer).digest('hex');
  result.target_user_download = 'PASS';
  result.downloaded_filename = download.suggestedFilename();
  result.downloaded_sha256 = sha;
  result.downloaded_size = buffer.length;
  result.downloaded_sha256_match = sha === localSha ? 'YES' : 'NO';
} catch (error) {
  result.target_user_download = `FAIL: ${error.message}`;
}

// 2. Anonymous — no redirect following, so the guard's 302 shows up as 302.
const anonContext = await browser.newContext({ acceptDownloads: true });
try {
  const response = await anonContext.request.get(`${BASE}/dashboard/${TARGET_TENANT}/reportability-archive`, {
    maxRedirects: 0,
  });
  result.anonymous_status = response.status();
  result.anonymous_location = response.headers()['location'] ?? null;
  result.anonymous_download = [302, 401, 403, 404].includes(response.status()) ? 'DENIED' : 'FAIL';
} catch (error) {
  result.anonymous_status = `error: ${error.message}`;
}
await anonContext.close();

// 3. Wrong tenant
try {
  const response = await page.goto(`${BASE}/dashboard/${FOREIGN_TENANT}/reportability-archive`, { waitUntil: 'domcontentloaded' });
  result.wrong_tenant_status = response ? response.status() : null;
  result.wrong_tenant_download = response && [403, 404].includes(response.status()) ? 'DENIED' : 'FAIL';
} catch (error) {
  result.wrong_tenant_status = `error: ${error.message}`;
}

await authContext.close();
await browser.close();

console.log(JSON.stringify(result, null, 2));

const ok = result.downloaded_sha256_match === 'YES'
  && result.anonymous_download === 'DENIED'
  && result.wrong_tenant_download === 'DENIED';
process.exit(ok ? 0 : 1);
