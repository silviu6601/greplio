// Step 32C — live verification of the authenticated Review Growth Manager
// forensic archive download.
//
// 1. The authenticated tenant admin/owner downloads the archive and the SHA-256
//    matches the on-disk artifact.
// 2. Anonymous access is denied (redirect to login, never the file).
// 3. A tenant the user does not belong to is denied.
// 4. The downloaded ZIP extracts cleanly and contains the contract files.
// Read-only: the script never writes to the application.
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { chromium } from 'playwright-core';
import { AUTH_STATE_PATH, PROJECT_ROOT } from './common.mjs';

const BASE = 'https://dev.greplio.com';
const TARGET_TENANT = '49d2c5a6-157a-406a-a547-84cc376fd2c8';
const FOREIGN_TENANT = '9f9cb521-cedc-375c-8768-ba7799c1f8c9';
const ARCHIVE_PATH = path.join(
  PROJECT_ROOT,
  'storage/app/greplio/review-growth/greplio-review-growth-step32c.zip',
);
const EXTRACT_DIR = path.join(PROJECT_ROOT, '.browser-qa/tmp/review-growth-archive-extract');

const result = {
  archive_path: ARCHIVE_PATH,
  archive_sha256_local: null,
  archive_bytes: null,
  target_user_download: 'FAIL',
  downloaded_sha256: null,
  downloaded_sha256_match: 'NO',
  downloaded_filename: null,
  anonymous_download: 'FAIL',
  anonymous_status: null,
  wrong_tenant_download: 'FAIL',
  wrong_tenant_status: null,
  extracted_cleanly: 'NO',
  required_files_present: 'NO',
  missing_files: [],
  extracted_file_count: 0,
  secret_scan_clean: 'UNKNOWN',
};

if (! fs.existsSync(ARCHIVE_PATH)) {
  console.log(JSON.stringify({ ...result, error: 'archive missing' }, null, 1));
  process.exit(1);
}

const archiveBuffer = fs.readFileSync(ARCHIVE_PATH);
result.archive_sha256_local = crypto.createHash('sha256').update(archiveBuffer).digest('hex');
result.archive_bytes = archiveBuffer.length;

const browser = await chromium.launch({ headless: true });

/* 1. Authenticated tenant admin/owner */
const authContext = await browser.newContext({ storageState: AUTH_STATE_PATH, acceptDownloads: true });
const page = await authContext.newPage();
await page.goto(`${BASE}/dashboard/${TARGET_TENANT}`, { waitUntil: 'domcontentloaded' });
await page.waitForTimeout(2500);

try {
  const downloadPromise = page.waitForEvent('download', { timeout: 60000 });
  await page
    .goto(`${BASE}/dashboard/${TARGET_TENANT}/review-growth-archive`, { waitUntil: 'domcontentloaded' })
    .catch(() => {});
  const download = await downloadPromise;
  const filePath = await download.path();
  const sha = crypto.createHash('sha256').update(fs.readFileSync(filePath)).digest('hex');
  result.target_user_download = 'PASS';
  result.downloaded_sha256 = sha;
  result.downloaded_sha256_match = sha === result.archive_sha256_local ? 'YES' : 'NO';
  result.downloaded_filename = download.suggestedFilename();

  /* 4. Extract cleanly and check the contract files. */
  fs.rmSync(EXTRACT_DIR, { recursive: true, force: true });
  fs.mkdirSync(EXTRACT_DIR, { recursive: true });
  const unzip = spawnSync('unzip', ['-qq', filePath, '-d', EXTRACT_DIR], { encoding: 'utf8' });
  result.extracted_cleanly = unzip.status === 0 ? 'YES' : `NO: ${(unzip.stderr || '').slice(0, 160)}`;

  const entries = [];
  const walk = (dir, prefix = '') => {
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
      const relative = prefix ? `${prefix}/${entry.name}` : entry.name;
      if (entry.isDirectory()) walk(path.join(dir, entry.name), relative);
      else entries.push(relative);
    }
  };
  walk(EXTRACT_DIR);

  const suffixes = ['README.md', 'HUMAN-READABLE-DECISION-REPORT.md', 'MANIFEST.json', 'SHA256SUMS', 'secret-scan.json', 'role.md', 'schema.json', 'playbook.json'];
  result.missing_files = suffixes.filter((suffix) => ! entries.some((entry) => entry.endsWith(suffix)));
  result.required_files_present = result.missing_files.length === 0 ? 'YES' : 'NO';
  result.extracted_file_count = entries.length;

  const secretScanPath = entries.find((entry) => entry.endsWith('secret-scan.json'));
  if (secretScanPath) {
    const scan = JSON.parse(fs.readFileSync(path.join(EXTRACT_DIR, secretScanPath), 'utf8'));
    result.secret_scan_clean = scan.clean === true ? 'YES' : 'NO';
  }
} catch (error) {
  result.target_user_download = `FAIL: ${error.message}`;
}

/* 2. Anonymous access */
const anonContext = await browser.newContext({ acceptDownloads: true });
const anonPage = await anonContext.newPage();
try {
  const response = await anonPage.goto(`${BASE}/dashboard/${TARGET_TENANT}/review-growth-archive`, {
    waitUntil: 'domcontentloaded',
  });
  const status = response ? response.status() : null;
  result.anonymous_status = status;
  result.anonymous_download =
    [302, 401, 403, 404].includes(status) || anonPage.url().includes('/login') ? 'DENIED' : 'FAIL';
} catch (error) {
  result.anonymous_status = `error: ${error.message}`;
}

/* 3. Foreign tenant */
try {
  const response = await page.goto(`${BASE}/dashboard/${FOREIGN_TENANT}/review-growth-archive`, {
    waitUntil: 'domcontentloaded',
  });
  result.wrong_tenant_status = response ? response.status() : null;
  result.wrong_tenant_download = response && [403, 404].includes(response.status()) ? 'DENIED' : 'FAIL';
} catch (error) {
  result.wrong_tenant_status = `error: ${error.message}`;
}

result.passed =
  result.target_user_download === 'PASS'
  && result.downloaded_sha256_match === 'YES'
  && result.anonymous_download === 'DENIED'
  && result.wrong_tenant_download === 'DENIED'
  && result.extracted_cleanly === 'YES'
  && result.required_files_present === 'YES'
  && result.secret_scan_clean === 'YES';

await browser.close();

console.log(JSON.stringify(result, null, 1));

if (! result.passed) {
  process.exitCode = 1;
}
