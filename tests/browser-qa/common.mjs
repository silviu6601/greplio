import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { spawnSync } from 'node:child_process';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
export const PROJECT_ROOT = path.resolve(__dirname, '..', '..');
export const BROWSER_QA_DIR = path.join(PROJECT_ROOT, '.browser-qa');
export const AUTH_STATE_PATH = path.join(BROWSER_QA_DIR, 'auth', 'state.json');
export const SCREENSHOTS_DIR = path.join(BROWSER_QA_DIR, 'screenshots');
export const REPORTS_DIR = path.join(BROWSER_QA_DIR, 'reports');
export const TMP_DIR = path.join(BROWSER_QA_DIR, 'tmp');

/**
 * Read a root .env value without ever printing it.
 */
export function envValue(name) {
  const file = path.join(PROJECT_ROOT, '.env');
  if (!fs.existsSync(file)) return undefined;
  const line = fs
    .readFileSync(file, 'utf8')
    .split(/\r?\n/)
    .find((l) => l.startsWith(`${name}=`));
  if (!line) return undefined;
  return line.slice(name.length + 1).trim();
}

export function qaCredentials() {
  // Preferred names: USER_TEST / USER_PASSWORD / LOGIN_URL. Repository-native
  // PLAYWRIGHT_* names are the compatibility fallback already used by the
  // existing e2e suite.
  const email = envValue('USER_TEST') || envValue('PLAYWRIGHT_EMAIL');
  const password = envValue('USER_PASSWORD') || envValue('PLAYWRIGHT_PASSWORD');
  const loginUrl =
    envValue('LOGIN_URL') ||
    envValue('PLAYWRIGHT_LOGIN_URL') ||
    'https://dev.greplio.com/login';
  if (!email || !password) {
    throw new Error('Browser QA credentials are missing from .env (USER_TEST/USER_PASSWORD or PLAYWRIGHT_EMAIL/PLAYWRIGHT_PASSWORD).');
  }
  return { email, password, loginUrl };
}

export function ensureDirs() {
  for (const dir of [BROWSER_QA_DIR, path.dirname(AUTH_STATE_PATH), SCREENSHOTS_DIR, REPORTS_DIR, TMP_DIR]) {
    fs.mkdirSync(dir, { recursive: true, mode: 0o700 });
  }
  fs.chmodSync(BROWSER_QA_DIR, 0o700);
  fs.chmodSync(path.dirname(AUTH_STATE_PATH), 0o700);
  if (fs.existsSync(AUTH_STATE_PATH)) fs.chmodSync(AUTH_STATE_PATH, 0o600);
}

export function runId() {
  return new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d{3}Z/, 'Z');
}

export function originOf(url) {
  try {
    return new URL(url).origin;
  } catch {
    return url.replace(/\/+$/, '');
  }
}

export function makeContactSheet(pngList, outPath) {
  // Deterministic thumbnail grid via PHP GD (no AI, no extra browser page).
  const script = path.join(TMP_DIR, 'contact-sheet.php');
  const list = pngList
    .map((p) => JSON.stringify(p))
    .join(',');
  const php = `<?php
$files = [${list}];
$cols = 4; $tw = 420; $th = 300; $pad = 12;
$rows = (int) ceil(count($files) / $cols);
$img = imagecreatetruecolor($cols * ($tw + $pad) + $pad, $rows * ($th + $pad) + $pad);
imagefilledrectangle($img, 0, 0, imagesx($img), imagesy($img), imagecolorallocate($img, 245, 245, 245));
foreach ($files as $i => $file) {
  if (! is_file($file)) continue;
  $src = imagecreatefromstring((string) file_get_contents($file));
  if (! $src) continue;
  $col = $i % $cols; $row = (int) floor($i / $cols);
  $x = $pad + $col * ($tw + $pad); $y = $pad + $row * ($th + $pad);
  $dst = imagecreatetruecolor($tw, $th);
  imagefilledrectangle($dst, 0, 0, $tw, $th, imagecolorallocate($dst, 255, 255, 255));
  $sw = imagesx($src); $sh = imagesy($src);
  $scale = min(($tw - 4) / $sw, ($th - 4) / $sh);
  $w = (int) round($sw * $scale); $h = (int) round($sh * $scale);
  imagecopyresampled($dst, $src, (int) (($tw - $w) / 2), (int) (($th - $h) / 2), 0, 0, $w, $h, $sw, $sh);
  imagepng($dst, $file . '.tile.png');
  imagecopy($img, imagecreatefrompng($file . '.tile.png'), $x, $y, 0, 0, $tw, $th);
  imagedestroy($dst);
}
imagepng($img, $out);
echo "ok\\n";
`;
  fs.writeFileSync(script, php, { mode: 0o700 });
  const res = spawnSync('php', [script], { encoding: 'utf8' });
  for (const f of pngList) {
    try {
      fs.unlinkSync(`${f}.tile.png`);
    } catch {}
  }
  if (res.status !== 0) return false;
  fs.unlinkSync(script);
  return fs.existsSync(outPath);
}

export function newPageWithCapture(browser, viewport) {
  return browser.newPage({
    viewport: { width: viewport.width, height: viewport.height },
  });
}

export function attachCapture(page) {
  const consoleErrors = [];
  const pageErrors = [];
  const networkIssues = [];
  const sensitivePatterns = /(authorization|set-cookie|x-csrf-token|api[_-]?key|password|token)/i;

  page.on('console', (msg) => {
    if (msg.type() === 'error') {
      const text = msg.text();
      if (!sensitivePatterns.test(text)) consoleErrors.push(text);
    }
  });
  page.on('pageerror', (err) => {
    const text = String(err?.message || err);
    if (!sensitivePatterns.test(text)) pageErrors.push(text);
  });
  page.on('requestfailed', (req) => {
    const url = req.url();
    if (!url.startsWith('https://dev.greplio.com')) return;
    const text = `${req.method()} ${url} ${req.failure()?.errorText || 'failed'}`;
    if (!sensitivePatterns.test(text)) networkIssues.push(text);
  });
  page.on('response', (res) => {
    const status = res.status();
    const url = res.url();
    if (!url.startsWith('https://dev.greplio.com')) return;
    if ([401, 403, 404, 419, 422, 429].includes(status) || status >= 500) {
      const text = `${status} ${res.request().method()} ${url}`;
      if (!sensitivePatterns.test(text)) networkIssues.push(text);
    }
  });
  return { consoleErrors, pageErrors, networkIssues };
}

export async function gotoOriginSafe(page, url) {
  const origin = originOf(url);
  if (!['https://dev.greplio.com'].includes(origin)) {
    throw new Error(`Refusing to navigate to non-allow-listed origin: ${origin}`);
  }
  return page.goto(url, { waitUntil: 'domcontentloaded', timeout: 60000 });
}

export function screenshotPath(runDir, name) {
  return path.join(runDir, name);
}

export async function screenshot(page, runDir, name) {
  const file = screenshotPath(runDir, name);
  await page.screenshot({ path: file, fullPage: false });
  return file;
}

export async function screenshotFull(page, runDir, name) {
  const file = screenshotPath(runDir, name);
  await page.screenshot({ path: file, fullPage: true });
  return file;
}
