// Step 36B — read-only capture of the productionized Dashboard + Profile Health.
// No writes, no provider calls, no external sends.
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright-core';
import { PROJECT_ROOT, SCREENSHOTS_DIR, ensureDirs, qaCredentials, screenshot } from './common.mjs';

const BASE = 'https://dev.greplio.com';
const TENANT_UUID = '49d2c5a6-157a-406a-a547-84cc376fd2c8';
const ROOT = `${BASE}/dashboard/${TENANT_UUID}`;
const ARTIFACT_DIR = path.join(PROJECT_ROOT, 'storage', 'app', 'greplio', 'dashboard', 'screenshots');
const RUN_DIR = path.join(SCREENSHOTS_DIR, `local-seo-step36b-${new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '')}`);
const RAW_PROVIDER = /(dataforseo|my_business_info|rating\.value|votes_count|available_attributes|people_also_search)/i;
const RANK_CLAIMS = /(rank higher|ranking guarantee|rank boost|seo score|boost your ranking|competitor ranks because)/i;
const LEGACY_LOCATION_BADGES = /(Greplio status|Risk Level|Setup required|At Risk|Go live)/i;
const INTERNAL_PLAN_COPY = /refreshing the plan|plans for \d+ locations/i;

ensureDirs();
fs.mkdirSync(RUN_DIR, { recursive: true, mode: 0o700 });
fs.mkdirSync(ARTIFACT_DIR, { recursive: true });

const result = { runDir: RUN_DIR, checks: {}, consoleErrors: [], screenshots: [], texts: {} };

function attach(page) {
  page.on('console', (msg) => {
    if (msg.type() === 'error') result.consoleErrors.push(msg.text().slice(0, 200));
  });
}

async function settle(page) {
  await page.waitForLoadState('networkidle', { timeout: 45000 }).catch(() => {});
  await page.waitForTimeout(1000);
}

async function text(page) {
  return (await page.locator('body').innerText()).replace(/[ \t]+/g, ' ');
}

async function overflow(page) {
  return page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
}

async function save(page, name) {
  const shot = await screenshot(page, RUN_DIR, name);
  fs.copyFileSync(shot, path.join(ARTIFACT_DIR, name));
  result.screenshots.push(shot);
}

async function login(browser, viewport) {
  const credentials = qaCredentials();
  const context = await browser.newContext({ viewport });
  const page = await context.newPage();
  attach(page);

  await page.goto(credentials.loginUrl, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.waitForTimeout(1200);
  await page.locator('input[type="email"], input[name="email"]').first().fill(credentials.email);
  await page.locator('input[type="password"]').first().fill(credentials.password);
  await page.locator('form button[type="submit"]').first().click();
  await page.waitForURL('**/dashboard/**', { timeout: 60000 }).catch(() => {});
  await page.waitForTimeout(2200);

  return { context, page };
}

const browser = await chromium.launch({ headless: true });

try {
  // Dashboard — desktop first viewport
  const desktop = await login(browser, { width: 1440, height: 1000 });
  await desktop.page.goto(ROOT, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await settle(desktop.page);

  let body = await text(desktop.page);
  result.texts.dashboard = body.slice(0, 2200);

  const positions = await desktop.page.evaluate(() => {
    const vh = window.innerHeight;
    const find = (re) => {
      for (const node of [...document.querySelectorAll('h2,h3,section,p,div')]) {
        const t = (node.innerText || '').replace(/\s+/g, ' ').trim();
        if (re.test(t) && t.length < 160) {
          const rect = node.getBoundingClientRect();
          return { top: Math.round(rect.top), visible: rect.top < vh };
        }
      }
      return null;
    };
    return {
      needs: find(/Needs your attention/i),
      ready: find(/Ready for you/i),
      health: find(/Local SEO health/i),
      charts: find(/rating trend|review activity|review distribution/i),
    };
  });
  result.positions = positions;
  result.checks.needs_you_in_first_viewport = positions.needs?.visible === true;
  result.checks.ready_for_you_in_first_viewport = positions.ready?.visible === true;
  result.checks.no_review_charts_on_home = positions.charts === null;
  result.checks.no_numeric_seo_score = ! /\b\d{1,3}\s*\/\s*100\b|SEO score/i.test(body);
  result.checks.no_ranking_claims = ! RANK_CLAIMS.test(body);
  result.checks.no_raw_provider_fields = ! RAW_PROVIDER.test(body);
  result.checks.no_horizontal_overflow = (await overflow(desktop.page)) <= 2;
  result.checks.no_stale_dashboard_subtitle = ! /Google reputation at a glance/i.test(body);
  result.checks.explicit_summary_units = /actions need you/i.test(body) || /action needs you/i.test(body);
  const seoWidth = await desktop.page.evaluate(() => {
    const heading = [...document.querySelectorAll('h2,h3,p,span')].find((node) => (node.innerText || '').trim().toLowerCase().startsWith('local seo health'));
    const section = heading ? heading.closest('section, .fi-section, div') : null;
    return section ? Math.round(section.getBoundingClientRect().width) : 0;
  });
  result.checks.local_seo_full_width = seoWidth > 900;
  result.checks.no_legacy_location_badges = ! LEGACY_LOCATION_BADGES.test(body);
  result.checks.no_internal_plan_copy = ! INTERNAL_PLAN_COPY.test(body);
  const dashboardHeadings = (body.match(/Dashboard/g) || []).length;
  result.checks.single_dashboard_heading = dashboardHeadings <= 2;
  await save(desktop.page, '04-step36b-dashboard-desktop.png');

  // Section captures (scroll positions on the same page)
  for (const [label, pattern, file] of [
    ['needs', /Needs your attention/i, '05-step36b-needs-you.png'],
    ['ready', /Ready for you/i, '06-step36b-ready-for-you.png'],
    ['health', /Local SEO health/i, '07-step36b-local-seo-health.png'],
    ['handled', /What Greplio handled/i, '08-step36b-handled.png'],
    ['changed', /What changed/i, '09-step36b-what-changed.png'],
    ['report', /Latest report/i, '10-step36b-latest-report.png'],
  ]) {
    const heading = desktop.page.getByText(pattern).first();

    if (await heading.isVisible().catch(() => false)) {
      await heading.scrollIntoViewIfNeeded().catch(() => {});
      await desktop.page.waitForTimeout(400);
      await save(desktop.page, file);
      result.checks[`section_${label}`] = true;
    } else {
      result.checks[`section_${label}`] = false;
    }
  }

  // Locations (Step 36B.1 truth unification)
  await desktop.page.goto(`${ROOT}/locations`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await settle(desktop.page);
  const locationsBody = await text(desktop.page);
  result.texts.locations = locationsBody.slice(0, 1600);
  result.checks.locations_canonical_columns = ['Monitoring', 'Local SEO health', 'Next step'].every((label) => locationsBody.includes(label));
  result.checks.locations_no_legacy_columns = ! LEGACY_LOCATION_BADGES.test(locationsBody);
  result.checks.locations_no_overflow = (await overflow(desktop.page)) <= 2;
  await save(desktop.page, '18-step36b1-locations-desktop.png');

  // Profile Health portfolio + drawers
  await desktop.page.goto(`${ROOT}/google-profile-health`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await settle(desktop.page);
  body = await text(desktop.page);
  result.texts.profileHealth = body.slice(0, 1800);
  result.checks.profile_health_inline_seo_health = /Workflow state/i.test(body) && /Local SEO health/i.test(body);
  result.checks.profile_health_summary_workflow_only = /locations checked/i.test(body) && ! /need attention/i.test(body);
  result.checks.profile_health_no_score = ! /\b\d{1,3}\s*\/\s*100\b|SEO score/i.test(body);
  await save(desktop.page, '11-step36b-profile-health-portfolio.png');

  const drawerTargets = [
    ['12-step36b-drawer-health.png', 0],
    ['13-step36b-drawer-second.png', 1],
  ];

  for (const [file, index] of drawerTargets) {
    await desktop.page.goto(`${ROOT}/google-profile-health`, { waitUntil: 'domcontentloaded', timeout: 60000 });
    await settle(desktop.page);

    const buttons = desktop.page.getByRole('button', { name: /Details/i });
    const count = await buttons.count();

    if (count > index) {
      await buttons.nth(index).click({ timeout: 15000 }).catch(() => {});
      await desktop.page.waitForTimeout(1500);
      const drawerBody = await text(desktop.page);
      result.checks[`drawer_${index}_seo_health`] = /Local SEO health/i.test(drawerBody) && /Profile basics/i.test(drawerBody);
      await save(desktop.page, file);
      await desktop.page.keyboard.press('Escape').catch(() => {});
      await desktop.page.waitForTimeout(500);
    }
  }

  await desktop.context.close();

  // Tablet + mobile (Dashboard + Profile Health)
  for (const [label, viewport, dashFile, healthFile] of [
    ['tablet', { width: 834, height: 1112 }, '14-step36b-dashboard-tablet.png', '15-step36b-profile-health-tablet.png'],
    ['mobile', { width: 390, height: 844 }, '16-step36b-dashboard-mobile.png', '17-step36b-profile-health-mobile.png'],
  ]) {
    const session = await login(browser, viewport);

    await session.page.goto(ROOT, { waitUntil: 'domcontentloaded', timeout: 60000 });
    await settle(session.page);
    result.checks[`${label}_dashboard_no_overflow`] = (await overflow(session.page)) <= 2;
    await save(session.page, dashFile);

    await session.page.goto(`${ROOT}/google-profile-health`, { waitUntil: 'domcontentloaded', timeout: 60000 });
    await settle(session.page);
    result.checks[`${label}_profile_health_no_overflow`] = (await overflow(session.page)) <= 2;
    await save(session.page, healthFile);

    await session.page.goto(`${ROOT}/locations`, { waitUntil: 'domcontentloaded', timeout: 60000 });
    await settle(session.page);
    result.checks[`${label}_locations_no_overflow`] = (await overflow(session.page)) <= 2;
    await save(session.page, `${label === 'tablet' ? '19' : '20'}-step36b1-locations-${label}.png`);

    await session.context.close();
  }

  result.checks.no_console_errors = result.consoleErrors.length === 0;
  result.failedChecks = Object.entries(result.checks).filter(([, passed]) => !passed).map(([name]) => name);
  result.passed = result.failedChecks.length === 0;
} finally {
  await browser.close();
}

console.log(JSON.stringify(result));
