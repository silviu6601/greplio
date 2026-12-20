import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const projectRoot = path.resolve(__dirname, '..', '..', '..', '..');

function loadLocalEnv() {
  const envFile = path.join(projectRoot, '.env.playwright');
  if (!fs.existsSync(envFile)) {
    return;
  }
  for (const rawLine of fs.readFileSync(envFile, 'utf8').split(/\r?\n/)) {
    const line = rawLine.trim();
    if (!line || line.startsWith('#')) {
      continue;
    }
    const equals = line.indexOf('=');
    if (equals === -1) {
      continue;
    }
    const key = line.slice(0, equals).trim();
    let value = line.slice(equals + 1).trim();
    if ((value.startsWith('"') && value.endsWith('"')) || (value.startsWith("'") && value.endsWith("'"))) {
      value = value.slice(1, -1);
    }
    if (process.env[key] === undefined) {
      process.env[key] = value;
    }
  }
}

loadLocalEnv();

const baseURL = process.env.PLAYWRIGHT_BASE_URL || 'http://127.0.0.1:8010';
const tenant = process.env.PLAYWRIGHT_TENANT_UUID;
const location = process.env.PLAYWRIGHT_LOCATION_ID;
const outRoot = process.argv[2]
  ? path.resolve(projectRoot, process.argv[2])
  : path.join(projectRoot, 'docs/ai-gbp-manager/feature-inventory/evidence');
const shotDir = path.join(outRoot, 'screenshots');
fs.mkdirSync(shotDir, { recursive: true });

const pages = [
  { id: 'public-home', title: 'Public home', path: '/' },
  { id: 'public-audit', title: 'Public free audit', path: '/free-business-analysis' },
  { id: 'dashboard', title: 'Customer dashboard', path: `/dashboard/${tenant}/dashboard` },
  { id: 'profile', title: 'Profile growth plan', path: `/dashboard/${tenant}/locations/${location}/profile` },
  { id: 'content', title: 'Content manager', path: `/dashboard/${tenant}/locations/${location}/content` },
  { id: 'guard', title: 'Profile guard', path: `/dashboard/${tenant}/locations/${location}/guard` },
  { id: 'review-growth', title: 'Review growth', path: `/dashboard/${tenant}/locations/${location}/review-growth` },
  { id: 'reviews', title: 'Review center', path: `/dashboard/${tenant}/locations/${location}/reviews` },
  { id: 'weekly', title: 'Weekly summary', path: `/dashboard/${tenant}/locations/${location}/weekly` },
  { id: 'access', title: 'Location access', path: `/dashboard/${tenant}/locations/${location}/access` },
];

function cleanText(value) {
  return String(value || '')
    .replace(/\s+/g, ' ')
    .trim()
    .slice(0, 1200);
}

function markerFor(body) {
  const lower = body.toLowerCase();
  const markers = {
    hasEmptyState: /no (data|results|records|reviews|items|topics|alerts)|nothing here|empty|no reviews|no changes|no activity/i.test(body),
    hasError: /\berror\b|exception|failed to|something went wrong|couldn'?t (load|finish|complete)/i.test(body),
    hasPlaceholder: /placeholder|coming soon|not implemented|todo/i.test(body),
    hasLoading: /\bloading\b|please wait|processing/i.test(body),
  };
  return markers;
}

async function login(page) {
  const email = process.env.PLAYWRIGHT_EMAIL;
  const password = process.env.PLAYWRIGHT_PASSWORD;
  if (!email || !password) {
    throw new Error('Missing PLAYWRIGHT_EMAIL / PLAYWRIGHT_PASSWORD');
  }

  await page.goto(`${baseURL}/login`, { waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(1500);
  await page.locator('input[name="email"]').first().fill(email);
  await page.locator('input[name="password"]').first().fill(password);
  const submit = page.locator('form').first().locator('button[type="submit"]').first();
  await Promise.all([
    page.waitForURL('**/dashboard/**', { timeout: 15000 }).catch(() => {}),
    submit.click(),
  ]);
  await page.waitForTimeout(2000);
  return true;
}

const browser = await chromium.launch();
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
const page = await context.newPage();

const results = [];
let authenticated = false;

for (const target of pages) {
  const entry = {
    id: target.id,
    title: target.title,
    path: target.path,
    url: null,
    status: null,
    finalUrl: null,
    screenshot: null,
    bodyText: '',
    markers: {},
    actions: { buttons: 0, links: 0, inputs: 0 },
    errors: [],
  };

  try {
    if (target.path.startsWith('/dashboard') && !authenticated) {
      await login(page);
      authenticated = true;
    }

    const consoleErrors = [];
    page.removeAllListeners('console');
    page.on('console', (msg) => {
      if (msg.type() === 'error') {
        consoleErrors.push(cleanText(msg.text()).slice(0, 200));
      }
    });

    const response = await page.goto(`${baseURL}${target.path}`, { waitUntil: 'domcontentloaded', timeout: 30000 });
    entry.status = response?.status() ?? null;
    await page.waitForLoadState('networkidle').catch(() => {});
    await page.waitForTimeout(1200);

    entry.url = page.url();
    entry.finalUrl = page.url();
    entry.bodyText = cleanText(await page.evaluate(() => document.body?.innerText || ''));
    entry.markers = markerFor(entry.bodyText);
    entry.actions = await page.evaluate(() => ({
      buttons: document.querySelectorAll('button').length,
      links: document.querySelectorAll('a').length,
      inputs: document.querySelectorAll('input, select, textarea').length,
    }));
    entry.errors = consoleErrors.slice(0, 5);

    const shotFile = `${target.id}.png`;
    await page.screenshot({ path: path.join(shotDir, shotFile), fullPage: false });
    entry.screenshot = `screenshots/${shotFile}`;
  } catch (error) {
    entry.errors.push(cleanText(error?.message || String(error)));
  }

  results.push(entry);
  console.log(`${target.id}: status=${entry.status ?? 'ERR'} buttons=${entry.actions.buttons} links=${entry.actions.links} inputs=${entry.actions.inputs} empty=${entry.markers.hasEmptyState} error=${entry.markers.hasError} placeholder=${entry.markers.hasPlaceholder}`);
}

await browser.close();

const report = {
  generatedAt: new Date().toISOString(),
  baseURL,
  tenant,
  location,
  pages: results,
};
fs.writeFileSync(path.join(outRoot, 'inventory-report.json'), `${JSON.stringify(report, null, 2)}\n`);
console.log(`\nReport written to ${path.join(outRoot, 'inventory-report.json')}`);
