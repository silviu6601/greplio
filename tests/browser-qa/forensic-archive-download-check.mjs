// Step 25A.2 — live verification of the authenticated forensic archive download.
//
// 1. Authenticated target user downloads the archive and the SHA-256 matches.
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
const OUT_DIR = path.join(PROJECT_ROOT, 'storage/app/greplio/review/private/forensic-step25a2');
const ARCHIVE_PATH = path.join(OUT_DIR, 'greplio-review-reply-forensic-step25a2.zip');

const localSha = crypto.createHash('sha256').update(fs.readFileSync(ARCHIVE_PATH)).digest('hex');
const result = {
  archive_sha256_local: localSha,
  target_user_download: 'FAIL',
  downloaded_sha256: null,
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
  await page.goto(`${BASE}/dashboard/${TARGET_TENANT}/review-reply-forensic-archive`, { waitUntil: 'domcontentloaded' }).catch(() => {});
  const download = await downloadPromise;
  const filePath = await download.path();
  const sha = crypto.createHash('sha256').update(fs.readFileSync(filePath)).digest('hex');
  result.target_user_download = 'PASS';
  result.downloaded_sha256 = sha;
  result.downloaded_sha256_match = sha === localSha ? 'YES' : 'NO';
  result.downloaded_filename = download.suggestedFilename();
} catch (error) {
  result.target_user_download = `FAIL: ${error.message}`;
}

// 3. Wrong tenant (authenticated, tenant the user is not a member of)
try {
  const response = await page.goto(`${BASE}/dashboard/${FOREIGN_TENANT}/review-reply-forensic-archive`, { waitUntil: 'domcontentloaded' });
  result.wrong_tenant_status = response ? response.status() : null;
  result.wrong_tenant_download = response && [403, 404].includes(response.status()) ? 'DENIED' : 'FAIL';
} catch (error) {
  result.wrong_tenant_status = `error: ${error.message}`;
}

await authContext.close();

// 2. Anonymous
const anonContext = await browser.newContext({ acceptDownloads: true });
const anonPage = await anonContext.newPage();

try {
  const response = await anonPage.goto(`${BASE}/dashboard/${TARGET_TENANT}/review-reply-forensic-archive`, { waitUntil: 'domcontentloaded' });
  result.anonymous_status = response ? response.status() : null;
  const landedOnLogin = anonPage.url().includes('/login') || anonPage.url().includes('/signin');
  result.anonymous_download = (response && [302, 401, 403, 404].includes(response.status())) || landedOnLogin ? 'DENIED' : 'FAIL';
  result.anonymous_final_url = anonPage.url();
} catch (error) {
  result.anonymous_status = `error: ${error.message}`;
}

await anonContext.close();
await browser.close();

fs.writeFileSync(path.join(OUT_DIR, 'download-verification.json'), `${JSON.stringify(result, null, 2)}\n`);
console.log(JSON.stringify(result, null, 2));
