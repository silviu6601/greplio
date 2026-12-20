import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const projectRoot = path.resolve(__dirname, '..', '..', '..', '..');

function loadEnv(prefix) {
  const envFile = path.join(projectRoot, '.env.playwright');
  if (!fs.existsSync(envFile)) {
    return {};
  }
  const values = {};
  for (const rawLine of fs.readFileSync(envFile, 'utf8').split(/\r?\n/)) {
    const line = rawLine.trim();
    if (!line || line.startsWith('#')) {
      continue;
    }
    const equals = line.indexOf('=');
    if (equals === -1) {
      continue;
    }
    values[line.slice(0, equals).trim()] = line.slice(equals + 1).trim();
  }

  const useDev = prefix === 'dev';
  const pick = (devKey, localKey, fallback = undefined) => {
    const key = useDev ? devKey : localKey;
    return values[key] ?? process.env[key] ?? fallback;
  };

  return {
    baseURL: useDev ? values.DEV_BASE_URL : process.env.PLAYWRIGHT_BASE_URL || 'http://127.0.0.1:8010',
    email: useDev ? values.DEV_EMAIL : values.PLAYWRIGHT_EMAIL,
    password: useDev ? values.DEV_PASSWORD : values.PLAYWRIGHT_PASSWORD,
    tenant: useDev ? values.DEV_TENANT_UUID : values.PLAYWRIGHT_TENANT_UUID,
    location: useDev ? values.DEV_LOCATION_ID : values.PLAYWRIGHT_LOCATION_ID,
    useDev,
  };
}

function cleanText(value) {
  return String(value || '').replace(/\s+/g, ' ').trim();
}

async function collectControls(page) {
  return page.evaluate(() => {
    const labelOf = (el) => {
      return cleanLabel(el.getAttribute('aria-label'))
        || cleanLabel(el.getAttribute('title'))
        || cleanLabel(el.textContent)
        || cleanLabel(el.getAttribute('name'))
        || '';
    };
    const cleanLabel = (v) => String(v || '').replace(/\s+/g, ' ').trim().slice(0, 120);
    const controls = [];
    for (const el of document.querySelectorAll('button, a, input, select, textarea, [role="button"], [role="tab"], [role="menuitem"]')) {
      const tag = el.tagName.toLowerCase();
      const rect = el.getBoundingClientRect();
      if (rect.width === 0 && rect.height === 0) {
        continue;
      }
      const type = el.getAttribute('type') || tag;
      controls.push({
        type,
        label: labelOf(el),
        href: el.tagName.toLowerCase() === 'a' ? el.getAttribute('href') : null,
        visible: true,
      });
    }
    return controls;
  });
}

function markers(body) {
  const lower = body.toLowerCase();
  return {
    empty: /no (data|results|records|reviews|items|topics|alerts|summary|change)|nothing here|no synchronized|no weekly|no current policy/i.test(body),
    error: /\berror\b|exception|failed to|something went wrong|couldn'?t (load|finish|complete)/i.test(body),
    placeholder: /placeholder|coming soon|not implemented|todo/i.test(body),
    loading: /\bloading\b|please wait|processing/i.test(body),
  };
}

const targetArg = process.argv[2] || 'dev';
const env = loadEnv(targetArg);
const outRoot = process.argv[3]
  ? path.resolve(projectRoot, process.argv[3])
  : path.join(projectRoot, 'docs/ai-gbp-manager/feature-inventory/evidence', targetArg);
const shotDir = path.join(outRoot, 'screenshots');
fs.mkdirSync(shotDir, { recursive: true });

if (!env.email || !env.password || !env.tenant) {
  console.error(`Missing credentials for target ${targetArg}.`);
  process.exit(2);
}

const browser = await chromium.launch();
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, locale: 'en-US' });
const page = await context.newPage();

const screens = [];
const controls = [];
let controlSeq = 0;

function slug(name) {
  return name.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
}

async function captureScreen(id, title, url, opts = {}) {
  const body = cleanText(await page.evaluate(() => document.body?.innerText || ''));
  const controlList = await collectControls(page);
  const screen = {
    id,
    title,
    url,
    bodyText: body.slice(0, 1800),
    markers: markers(body),
    controlsCount: controlList.length,
    screenshots: {},
  };

  for (const width of opts.viewports || [1440]) {
    if (width !== 1440) {
      await page.setViewportSize({ width, height: width === 320 ? 568 : 844 });
      await page.waitForTimeout(500);
    }
    const file = `${id}-${width}.png`;
    await page.screenshot({ path: path.join(shotDir, file), fullPage: false });
    screen.screenshots[String(width)] = `screenshots/${file}`;
  }
  if ((opts.viewports || [1440]).some((w) => w !== 1440)) {
    await page.setViewportSize({ width: 1440, height: 1000 });
    await page.waitForTimeout(300);
  }

  for (const control of controlList) {
    controlSeq += 1;
    controls.push({
      id: `CTL-${String(controlSeq).padStart(3, '0')}`,
      screen_id: id,
      feature_id: opts.featureId || 'UNKNOWN',
      label: control.label,
      type: control.type,
      href: control.href,
      expected_behavior: 'UNKNOWN',
      observed_behavior: 'NOT_EXERCISED',
      persistence: 'NOT_EXERCISED',
      evidence: screen.screenshots['1440'] || null,
      status: 'NOT EXERCISED',
    });
  }

  screens.push(screen);
  return screen;
}

async function login() {
  await page.goto(`${env.baseURL}/login`, { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForTimeout(1800);
  await page.locator('input[name="email"]').first().fill(env.email);
  await page.locator('input[name="password"]').first().fill(env.password);
  await Promise.all([
    page.waitForURL('**/dashboard/**', { timeout: 25000 }).catch(() => {}),
    page.locator('form').first().locator('button[type="submit"]').first().click(),
  ]);
  await page.waitForTimeout(2500);
  await page.waitForLoadState('networkidle').catch(() => {});
}

await login();

const navLinks = await page.evaluate((tenant) => {
  return [...new Set(
    [...document.querySelectorAll('a[href]')]
      .map((a) => a.getAttribute('href'))
      .filter((href) => href && (href.includes(`/dashboard/${tenant}`) || href.includes('/locations/')))
      .filter((href) => !href.includes('/login')),
  )];
}, env.tenant);

const locationFromNav = (navLinks
  .map((href) => href.match(/\/locations\/(\d+)\//))
  .find((m) => m) || [])[1];
const locationId = env.location || locationFromNav || '75';

console.log(`Logged in to ${env.baseURL} as ${env.email}`);
console.log('Discovered navigation links:');
console.log(navLinks.join('\n'));
console.log(`Resolved location id: ${locationId}`);

const homeUrl = `${env.baseURL}/dashboard/${env.tenant}/dashboard`;
await page.goto(homeUrl, { waitUntil: 'domcontentloaded', timeout: 30000 });
await page.waitForLoadState('networkidle').catch(() => {});
await page.waitForTimeout(1000);
await captureScreen('dashboard', 'Dashboard', page.url(), { viewports: [1440, 768, 390, 320], featureId: 'G2-01' });

const sections = [
  ['profile', 'Profile Growth Plan', 'G2-05'],
  ['content', 'Content Manager', 'G4-01'],
  ['guard', 'Profile Guard', 'G4-08'],
  ['review-growth', 'Review Growth', 'G4-07'],
  ['reviews', 'Review Center', 'G4-05'],
  ['weekly', 'Weekly Summary', 'G4-09'],
  ['access', 'Location Access', 'G2-07'],
];

for (const [key, title, featureId] of sections) {
  const url = `${env.baseURL}/dashboard/${env.tenant}/locations/${locationId}/${key}`;
  const response = await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForLoadState('networkidle').catch(() => {});
  await page.waitForTimeout(800);
  if (response && response.status() >= 400) {
    console.log(`${key}: HTTP ${response.status()}`);
  }
  await captureScreen(key, title, page.url(), { viewports: key === 'profile' ? [1440, 390] : [1440], featureId });
  console.log(`${key}: ${screens.at(-1).controlsCount} controls, empty=${screens.at(-1).markers.empty}, error=${screens.at(-1).markers.error}`);
}

await browser.close();

const report = {
  generatedAt: new Date().toISOString(),
  target: targetArg,
  baseURL: env.baseURL,
  tenant: env.tenant,
  location: env.location,
  navLinks,
  screens,
  controls,
  counts: {
    screensInspected: screens.length,
    controlsIdentified: controls.length,
    controlsExercised: 0,
    controlsPassed: 0,
    controlsFailed: 0,
  },
};
fs.writeFileSync(path.join(outRoot, 'walkthrough.json'), `${JSON.stringify(report, null, 2)}\n`);
console.log(`\nWalkthrough report: ${path.join(outRoot, 'walkthrough.json')}`);
