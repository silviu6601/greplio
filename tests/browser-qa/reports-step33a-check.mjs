// Step 33A — live DEV verification of the Reports page, its actions (after the
// makeGetUtility runtime fix) and the Reports forensic archive download.
//
// Read-only: it never submits a report action (no production report rows are
// created) and never sends an email.
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { chromium } from 'playwright-core';
import { AUTH_STATE_PATH, PROJECT_ROOT, SCREENSHOTS_DIR, ensureDirs, screenshot } from './common.mjs';

const BASE = 'https://dev.greplio.com';
const TENANT = '49d2c5a6-157a-406a-a547-84cc376fd2c8';
const FOREIGN_TENANT = '9f9cb521-cedc-375c-8768-ba7799c1f8c9';
const REPORTS_URL = `${BASE}/dashboard/${TENANT}/reports`;
const ARCHIVE_URL = `${BASE}/dashboard/${TENANT}/reports-archive`;
const ARCHIVE_PATH = path.join(PROJECT_ROOT, 'storage/app/greplio/reports/greplio-reports-step33a.zip');
const EXTRACT_DIR = path.join(PROJECT_ROOT, '.browser-qa/tmp/reports-step33a-extract');
const RUN_STAMP = new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '');
const RUN_DIR = path.join(SCREENSHOTS_DIR, `reports-step33a-${RUN_STAMP}`);
const RUNTIME_ERROR_TEXT = 'makeGetUtility';

ensureDirs();
fs.mkdirSync(RUN_DIR, { recursive: true, mode: 0o700 });

const result = {
  reports_url: REPORTS_URL,
  runDir: RUN_DIR,
  reports_page_loaded: 'FAIL',
  reports_page_subtitle: 'FAIL',
  add_automatic_report_modal: 'FAIL',
  generate_report_modal: 'FAIL',
  runtime_error_visible: 'NO',
  console_errors: [],
  screenshots: [],
  archive_sha_match: 'NO',
  archive_sha256: null,
  anonymous_download: 'FAIL',
  foreign_tenant_download: 'FAIL',
  extracted_cleanly: 'NO',
  required_folders_present: 'NO',
  missing_folders: [],
  secret_scan_clean: 'UNKNOWN',
  passed: false,
};

const browser = await chromium.launch({ headless: true });
const context = await browser.newContext({ storageState: AUTH_STATE_PATH, acceptDownloads: true, viewport: { width: 1440, height: 1000 } });
const page = await context.newPage();
const consoleErrors = [];

page.on('console', (msg) => {
  if (msg.type() !== 'error') return;

  const text = msg.text();

  /*
   * This script deliberately requests a foreign tenant's archive to prove the
   * 403; that intentional response is not a page defect.
   */
  if (text.includes('status of 403')) return;

  consoleErrors.push(text.slice(0, 200));
});

/* 1. Reports page */
await page.goto(REPORTS_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
await page.waitForTimeout(2500);

const bodyText = (await page.locator('body').innerText()).replace(/\s+/g, ' ');
result.reports_page_loaded = bodyText.includes('Reports') ? 'PASS' : 'FAIL';
result.reports_page_subtitle = /What happened, what Greplio prepared/i.test(bodyText) ? 'PASS' : 'FAIL';
result.runtime_error_visible = bodyText.includes(RUNTIME_ERROR_TEXT) ? 'YES' : 'NO';
result.screenshots.push(await screenshot(page, RUN_DIR, '01-reports-desktop.png'));

/* 2. Generate report modal (opened, never submitted) (opened, never submitted) */
try {
  await page.getByRole('button', { name: /^Generate report$/i }).first().click({ timeout: 20000 });
  await page.waitForTimeout(2500);
  const modalText = (await page.locator('body').innerText()).replace(/\s+/g, ' ');

  result.generate_report_modal = /Report type/i.test(modalText) && /Period start/i.test(modalText) ? 'PASS' : 'FAIL';
  result.runtime_error_visible = modalText.includes(RUNTIME_ERROR_TEXT) ? 'YES' : result.runtime_error_visible;
  result.screenshots.push(await screenshot(page, RUN_DIR, '03-generate-report-modal.png'));

  const closeGenerate = page.getByRole('button', { name: /^(Close|Cancel)$/i }).first();

  if (await closeGenerate.isVisible().catch(() => false)) {
    await closeGenerate.click({ timeout: 8000 }).catch(() => {});
  } else {
    await page.keyboard.press('Escape').catch(() => {});
  }

  await page.waitForTimeout(1500);
} catch (error) {
  result.generate_report_modal = `FAIL: ${error.message}`;
}

/* Fresh page load so no modal overlay can swallow the next header click. */
await page.goto(REPORTS_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
await page.waitForTimeout(2500);

/* 3. Add automatic report modal (the exact DEV failure path) */
try {
  await page.getByRole('button', { name: /Add automatic report/i }).first().click({ timeout: 20000 });
  await page.waitForTimeout(2500);
  const modalText = (await page.locator('body').innerText()).replace(/\s+/g, ' ');

  result.add_automatic_report_modal = /How often\?/i.test(modalText) && ! modalText.includes(RUNTIME_ERROR_TEXT) ? 'PASS' : 'FAIL';
  result.runtime_error_visible = modalText.includes(RUNTIME_ERROR_TEXT) ? 'YES' : result.runtime_error_visible;
  result.screenshots.push(await screenshot(page, RUN_DIR, '02-add-automatic-report-modal.png'));

  const closeModal = page.getByRole('button', { name: /^(Close|Cancel)$/i }).first();

  if (await closeModal.isVisible().catch(() => false)) {
    await closeModal.click({ timeout: 8000 }).catch(() => {});
  } else {
    await page.keyboard.press('Escape').catch(() => {});
  }

  await page.waitForTimeout(2000);
} catch (error) {
  result.add_automatic_report_modal = `FAIL: ${error.message}`;
}

/* 4. Archive download: authenticated, SHA-identical */
const localSha = fs.existsSync(ARCHIVE_PATH)
  ? crypto.createHash('sha256').update(fs.readFileSync(ARCHIVE_PATH)).digest('hex')
  : null;
result.archive_sha256 = localSha;

try {
  const downloadPromise = page.waitForEvent('download', { timeout: 60000 });
  await page.goto(ARCHIVE_URL, { waitUntil: 'domcontentloaded' }).catch(() => {});
  const download = await downloadPromise;
  const filePath = await download.path();
  const sha = crypto.createHash('sha256').update(fs.readFileSync(filePath)).digest('hex');
  result.archive_sha_match = sha === localSha ? 'YES' : 'NO';

  fs.rmSync(EXTRACT_DIR, { recursive: true, force: true });
  fs.mkdirSync(EXTRACT_DIR, { recursive: true });
  const unzip = spawnSync('unzip', ['-qq', filePath, '-d', EXTRACT_DIR], { encoding: 'utf8' });
  result.extracted_cleanly = unzip.status === 0 ? 'YES' : `NO: ${(unzip.stderr || '').slice(0, 140)}`;

  const entries = [];
  const walk = (dir, prefix = '') => {
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
      const relative = prefix ? `${prefix}/${entry.name}` : entry.name;
      if (entry.isDirectory()) walk(path.join(dir, entry.name), relative);
      else entries.push(relative);
    }
  };
  walk(EXTRACT_DIR);

  const requiredFolders = ['current', 'architecture', 'period-audit', 'truth-packets', 'vnext', 'prompt', 'playbook', 'comparisons', 'evidence', 'screenshots', 'tests'];
  result.missing_folders = requiredFolders.filter((folder) => ! entries.some((entry) => entry.includes(`/${folder}/`)));
  result.required_folders_present = result.missing_folders.length === 0 ? 'YES' : 'NO';
  result.extracted_file_count = entries.length;

  const secretScanFile = entries.find((entry) => entry.endsWith('secret-scan.json'));
  if (secretScanFile) {
    const scan = JSON.parse(fs.readFileSync(path.join(EXTRACT_DIR, secretScanFile), 'utf8'));
    result.secret_scan_clean = scan.clean === true ? 'YES' : 'NO';
  }
} catch (error) {
  result.archive_sha_match = `FAIL: ${error.message}`;
}

/* 5. Anonymous + foreign tenant */
const anon = await browser.newContext({ acceptDownloads: true });
const anonPage = await anon.newPage();
try {
  const response = await anonPage.goto(ARCHIVE_URL, { waitUntil: 'domcontentloaded' });
  const status = response ? response.status() : null;
  result.anonymous_download = [302, 401, 403, 404].includes(status) || anonPage.url().includes('/login') ? 'DENIED' : 'FAIL';
  result.anonymous_status = status;
} catch (error) {
  result.anonymous_download = `error: ${error.message}`;
}

try {
  const response = await page.goto(`${BASE}/dashboard/${FOREIGN_TENANT}/reports-archive`, { waitUntil: 'domcontentloaded' });
  result.foreign_tenant_download = response && [403, 404].includes(response.status()) ? 'DENIED' : 'FAIL';
  result.foreign_tenant_status = response ? response.status() : null;
} catch (error) {
  result.foreign_tenant_download = `error: ${error.message}`;
}

result.console_errors = consoleErrors;
await browser.close();

result.passed =
  result.reports_page_loaded === 'PASS'
  && result.runtime_error_visible === 'NO'
  && result.add_automatic_report_modal === 'PASS'
  && result.generate_report_modal === 'PASS'
  && result.archive_sha_match === 'YES'
  && result.anonymous_download === 'DENIED'
  && result.foreign_tenant_download === 'DENIED'
  && result.extracted_cleanly === 'YES'
  && result.required_folders_present === 'YES'
  && result.secret_scan_clean === 'YES'
  && result.console_errors.length === 0;

console.log(JSON.stringify(result, null, 1));

if (! result.passed) {
  process.exitCode = 1;
}
