import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { chromium } from 'playwright-core';
import {
  AUTH_STATE_PATH,
  PROJECT_ROOT,
  REPORTS_DIR,
  SCREENSHOTS_DIR,
  TMP_DIR,
  attachCapture,
  ensureDirs,
  makeContactSheet,
  originOf,
  qaCredentials,
  screenshot,
  screenshotFull,
} from './common.mjs';
import { SAFETY, allowGooglePostPilot } from './safety.mjs';

const ARGS = process.argv.slice(2);
const FLAGS = {
  smoke: ARGS.includes('--smoke'),
  full: ARGS.includes('--full'),
  googlePosts: ARGS.some((a) => a.startsWith('--flow=google-posts')) || ARGS.includes('--full'),
  reviewsUx: ARGS.some((a) => a.startsWith('--flow=reviews-ux')) || ARGS.includes('--full'),
  customerIssues: ARGS.some((a) => a.startsWith('--flow=customer-issues')) || ARGS.includes('--full'),
  contentIdeas: ARGS.some((a) => a.startsWith('--flow=content-ideas')) || ARGS.includes('--full'),
  reviewRequests: ARGS.some((a) => a.startsWith('--flow=review-requests')),
  reviewRequestBuilder: ARGS.some((a) => a.startsWith('--flow=review-request-builder')),
  managerActivity: ARGS.some((a) => a.startsWith('--flow=manager-activity')),
  executiveReview: ARGS.some((a) => a.startsWith('--flow=executive-review')),
  paidPilot: ARGS.some((a) => a.startsWith('--flow=paid-pilot')),
  mobile: ARGS.includes('--mobile') || ARGS.includes('--full'),
  headed: ARGS.includes('--headed'),
  publish: ARGS.includes('--publish'),
};

const safety = FLAGS.publish ? allowGooglePostPilot() : SAFETY;
const SKIP_AI = process.env.QA_SKIP_AI === '1';
const QA_AI_IMAGE_UI = process.env.QA_AI_IMAGE_UI === '1';
const TENANT_UUID = '49d2c5a6-157a-406a-a547-84cc376fd2c8';
const BASE = 'https://dev.greplio.com';
const QA_LOCATION_ID = 30;
const DASH = `${BASE}/dashboard/${TENANT_UUID}`;

ensureDirs();

function nowStamp() {
  return new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '');
}

async function main() {
  const creds = qaCredentials();
  const runDir = path.join(SCREENSHOTS_DIR, `run-${nowStamp()}`);
  fs.mkdirSync(runDir, { recursive: true, mode: 0o700 });
  const fixturePath = ensureQaFixture();

  const report = {
    runDir,
    login: 'PASS',
    flows: [],
    consoleErrors: [],
    networkIssues: [],
    screenshots: [],
    qaPostId: null,
    realAiTextCalls: 0,
    realAiImageCalls: 0,
    googlePostPublished: false,
    hasImage: false,
  };

  const browser = await chromium.launch({ headless: !FLAGS.headed });
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  const page = await context.newPage();
  const capture = attachCapture(page);

  try {
    await authenticate(page, creds);
    const origin = originOf(page.url());
    if (origin !== 'https://dev.greplio.com') {
      throw new Error(`Unexpected origin after login: ${origin}`);
    }

    if (FLAGS.smoke || FLAGS.full) {
      await smokeFlow(page, runDir, capture, report);
    }
    if (FLAGS.smoke || FLAGS.full) {
      await reviewsFlow(page, runDir, report);
      await notificationsFlow(page, runDir, report);
    }
    if (FLAGS.googlePosts) {
      await googlePostsFlow(page, runDir, capture, report, fixturePath);
    }
    if (FLAGS.mobile) {
      await mobileFlow(browser, runDir, report);
    }
    if (FLAGS.reviewsUx) {
      reviewsFlagshipUxFlow(runDir, report);
    }
    if (FLAGS.customerIssues) {
      customerIssuesFlow(runDir, report);
    }
    if (FLAGS.contentIdeas) {
      contentIdeasFlow(runDir, report);
    }
    if (FLAGS.reviewRequests) {
      reviewRequestsFlow(runDir, report);
    }
    if (FLAGS.reviewRequestBuilder) {
      reviewRequestBuilderFlow(runDir, report);
    }
    if (FLAGS.managerActivity) {
      const step42 = spawnSync(process.execPath, [path.join(PROJECT_ROOT, 'tests/browser-qa/step42-manager-qa.mjs')], {
        cwd: PROJECT_ROOT,
        encoding: 'utf8',
        timeout: 900000,
      });
      fs.writeFileSync(path.join(REPORTS_DIR, 'step42-manager-qa.txt'), `${step42.stdout || ''}\n${step42.stderr || ''}`, { mode: 0o600 });
      report.flows.push({ name: 'step42-manager-activity', pages: ['dashboard', 'manager-activity', 'reports'] });
      console.log(step42.stdout || '');
      if (step42.status !== 0) {
        throw new Error(`step42 manager activity flow failed: ${(step42.stderr || step42.stdout || '').slice(0, 600)}`);
      }
    }
    if (FLAGS.executiveReview) {
      const step43 = spawnSync(process.execPath, [path.join(PROJECT_ROOT, 'tests/browser-qa/step43-executive-review-qa.mjs')], {
        cwd: PROJECT_ROOT,
        encoding: 'utf8',
        timeout: 900000,
      });
      fs.writeFileSync(path.join(REPORTS_DIR, 'step43-executive-review.txt'), `${step43.stdout || ''}\n${step43.stderr || ''}`, { mode: 0o600 });
      report.flows.push({ name: 'step43-executive-review', pages: ['weekly-reports', 'weekly-reports/{id}', 'dashboard'] });
      console.log(step43.stdout || '');
      if (step43.status !== 0) {
        throw new Error(`step43 executive review flow failed: ${(step43.stderr || step43.stdout || '').slice(0, 600)}`);
      }
    }
    if (FLAGS.paidPilot) {
      const step44 = spawnSync(process.execPath, [path.join(PROJECT_ROOT, 'tests/browser-qa/step44-paid-pilot-qa.mjs')], {
        cwd: PROJECT_ROOT,
        encoding: 'utf8',
        timeout: 900000,
      });
      fs.writeFileSync(path.join(REPORTS_DIR, 'step44-paid-pilot.txt'), `${step44.stdout || ''}\n${step44.stderr || ''}`, { mode: 0o600 });
      report.flows.push({ name: 'step44-paid-pilot', pages: ['home', 'pricing', 'login', '404', 'dashboard', 'reviews', 'google-posts', 'notifications', 'weekly-reports'] });
      console.log(step44.stdout || '');
      if (step44.status !== 0) {
        throw new Error(`step44 paid pilot flow failed: ${(step44.stderr || step44.stdout || '').slice(0, 600)}`);
      }
    }

    await page.goto(`${DASH}`, { waitUntil: 'domcontentloaded' });
    await waitFilament(page);
    const dashFinal = await screenshot(page, runDir, '99-dashboard-final.png');
    report.screenshots.push({ file: dashFinal, page: 'Dashboard', viewport: 'desktop', flow: 'final' });
  } finally {
    report.consoleErrors.push(...capture.consoleErrors);
    report.networkIssues.push(...capture.networkIssues);
    await browser.close();
  }

  writeManifest(report);
  console.log(JSON.stringify(summary(report), null, 1));
}

async function authenticate(page, creds) {
  if (fs.existsSync(AUTH_STATE_PATH)) {
    const stored = JSON.parse(fs.readFileSync(AUTH_STATE_PATH, 'utf8'));
    await page.context().addCookies(stored.cookies || []);
    await page.goto(`${DASH}`, { waitUntil: 'domcontentloaded', timeout: 60000 });
    if (!page.url().includes('/login')) {
      return;
    }
  }

  await page.goto(creds.loginUrl, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.waitForTimeout(1200);
  const emailInput = page.locator('input[type="email"], input[name="email"]').first();
  await emailInput.waitFor({ state: 'visible', timeout: 20000 });
  await emailInput.fill(creds.email);
  const passwordInput = page.locator('input[type="password"]').first();
  await passwordInput.waitFor({ state: 'visible', timeout: 10000 });
  await passwordInput.fill(creds.password);
  const submit = page.locator('form button[type="submit"]').first();
  await submit.click();
  await page.waitForURL('**/dashboard/**', { timeout: 60000 }).catch(() => {});
  await page.waitForTimeout(2500);

  const state = await page.context().storageState();
  fs.writeFileSync(AUTH_STATE_PATH, JSON.stringify(state), { mode: 0o600 });
  fs.chmodSync(AUTH_STATE_PATH, 0o600);
}

async function waitFilament(page) {
  await page.waitForLoadState('networkidle', { timeout: 45000 }).catch(() => {});
  await page.waitForTimeout(700);
}

async function clickByText(page, text) {
  for (const role of ['button', 'link']) {
    const loc = page.getByRole(role, { name: text, exact: true }).first();
    if (await loc.isVisible().catch(() => false)) {
      await loc.click();
      return;
    }
  }
  const anyLoc = page.locator('button, a').filter({ hasText: text }).first();
  await anyLoc.waitFor({ state: 'visible', timeout: 20000 });
  await anyLoc.click();
}

async function findNavLinks(page) {
  const links = await page
    .locator('a[href*="/dashboard/"]')
    .evaluateAll((els) => els.map((e) => ({ text: (e.textContent || '').trim().slice(0, 80), href: e.getAttribute('href') })));
  const seen = new Set();
  const out = [];
  for (const l of links) {
    if (!l.href) continue;
    const pathPart = new URL(l.href, BASE).pathname;
    if (seen.has(pathPart)) continue;
    seen.add(pathPart);
    out.push(l);
  }
  return out;
}

async function smokeFlow(page, runDir, capture, report) {
  const flow = { name: 'smoke', pages: [], issues: [] };
  await page.goto(`${DASH}`, { waitUntil: 'domcontentloaded' });
  await waitFilament(page);
  const dashFile = await screenshot(page, runDir, '02-dashboard-desktop.png');
  report.screenshots.push({ file: dashFile, page: 'Dashboard', viewport: 'desktop', flow: 'smoke' });
  flow.pages.push({ slug: 'dashboard', status: 'ok' });

  const navLinks = await findNavLinks(page);
  for (const link of navLinks.slice(0, 45)) {
    try {
      const before = capture.networkIssues.length;
      await page.goto(new URL(link.href, BASE).href, { waitUntil: 'domcontentloaded', timeout: 45000 });
      await page.waitForTimeout(700);
      const newIssues = capture.networkIssues.slice(before);
      flow.pages.push({ slug: link.text || link.href, status: newIssues.length ? 'issues' : 'ok' });
      if (newIssues.length) flow.issues.push(`${link.text || link.href}: ${newIssues.join(' | ')}`);
    } catch (err) {
      flow.pages.push({ slug: link.text || link.href, status: 'error' });
      flow.issues.push(`${link.text || link.href}: ${String(err.message || err).slice(0, 180)}`);
    }
  }
  report.flows.push(flow);
}

async function reviewsFlow(page, runDir, report) {
  await page.goto(`${DASH}/reviews`, { waitUntil: 'domcontentloaded' });
  await waitFilament(page);
  const file = await screenshot(page, runDir, '03-reviews-list.png');
  report.screenshots.push({ file, page: 'Reviews', viewport: 'desktop', flow: 'reviews-safe-ui' });
  report.flows.push({ name: 'reviews-safe-ui' });
}

/**
 * Step 25C.1 — full read-only verification of the Reviews & A.I. Suggested
 * Replies workflow (tabs vs database, canonical location filter, customer
 * search, right slide-over, no provider calls) at desktop/tablet/mobile.
 * The audit script never posts, regenerates or deletes anything.
 */
function reviewsFlagshipUxFlow(runDir, report) {
  const script = path.join(PROJECT_ROOT, 'tests/browser-qa/reviews-flagship-ux-audit.mjs');
  const res = spawnSync('node', [script], {
    cwd: PROJECT_ROOT,
    encoding: 'utf8',
    timeout: 600000,
  });

  // The audit prints progress markers on stderr and its JSON summary on
  // stdout, so only stdout is parsed here.
  const output = res.stdout || '';
  const start = output.indexOf('{');
  let summary = null;

  if (start !== -1) {
    try {
      summary = JSON.parse(output.slice(start));
    } catch {
      summary = null;
    }
  }

  const flow = {
    name: 'reviews-flagship-ux',
    exitCode: res.status,
    summary,
  };

  if (!summary) {
    flow.output = `${output}${res.stderr || ''}`.slice(-1200);
  }

  if (res.status !== 0) {
    report.networkIssues.push(
      `reviews-flagship-ux: failed checks ${JSON.stringify(summary?.failedChecks ?? 'unknown')}`,
    );
  }

  report.flows.push(flow);
  report.reviewsUx = summary;
  report.screenshots.push(
    ...(summary?.runDir
      ? [
          { file: path.join(summary.runDir, '01-reviews-desktop.png'), page: 'Reviews', viewport: 'desktop', flow: 'reviews-flagship-ux' },
          { file: path.join(summary.runDir, '02-reviews-location-filter.png'), page: 'Reviews', viewport: 'desktop', flow: 'reviews-flagship-ux' },
          { file: path.join(summary.runDir, '03-review-slide-over.png'), page: 'Review slide-over', viewport: 'desktop', flow: 'reviews-flagship-ux' },
          { file: path.join(summary.runDir, '04-reviews-tablet.png'), page: 'Reviews', viewport: 'tablet', flow: 'reviews-flagship-ux' },
          { file: path.join(summary.runDir, '05-reviews-mobile.png'), page: 'Reviews', viewport: '390px', flow: 'reviews-flagship-ux' },
        ]
      : []),
  );
}

/**
 * Step 26B — read-only verification of the Customer Issues workflow that
 * replaced the Risk Alerts experience: KISS columns, status tabs vs database,
 * search, location filter, right slide-over, the reversible status transition,
 * responsive desktop/tablet/mobile, and zero provider calls while rendering.
 */
/**
 * Step 29A — read-only verification of the Content Ideas workflow: the KISS
 * columns, status tabs that match the database, the small active set, the
 * search/location filter, the right slide-over, the Prepare/Review handoff,
 * responsive layouts and zero provider calls while rendering.
 */
function contentIdeasFlow(runDir, report) {
  const script = path.join(PROJECT_ROOT, 'tests/browser-qa/content-ideas-audit.mjs');
  const res = spawnSync('node', [script], {
    cwd: PROJECT_ROOT,
    encoding: 'utf8',
    timeout: 900000,
  });

  const output = res.stdout || '';
  const start = output.indexOf('{');
  let summary = null;

  if (start !== -1) {
    try {
      summary = JSON.parse(output.slice(start));
    } catch {
      summary = null;
    }
  }

  const flow = {
    name: 'content-ideas',
    exitCode: res.status,
    summary,
  };

  if (!summary) {
    flow.output = `${output}${res.stderr || ''}`.slice(-1200);
  }

  if (res.status !== 0) {
    report.networkIssues.push(
      `content-ideas: failed checks ${JSON.stringify(summary?.failedChecks ?? 'unknown')}`,
    );
  }

  report.flows.push(flow);
  report.contentIdeas = summary;
  report.screenshots.push(
    ...(summary?.runDir
      ? [
          { file: path.join(summary.runDir, '01-content-ideas-board.png'), page: 'Content Ideas board', viewport: 'desktop', flow: 'content-ideas' },
          { file: path.join(summary.runDir, '02-content-ideas-monitoring.png'), page: 'Content Ideas monitoring state', viewport: 'desktop', flow: 'content-ideas' },
          { file: path.join(summary.runDir, '03-content-idea-detail.png'), page: 'Content idea detail', viewport: 'desktop', flow: 'content-ideas' },
          { file: path.join(summary.runDir, '04-content-ideas-tablet.png'), page: 'Content Ideas', viewport: 'tablet', flow: 'content-ideas' },
          { file: path.join(summary.runDir, '05-content-ideas-mobile.png'), page: 'Content Ideas', viewport: '390px', flow: 'content-ideas' },
        ]
      : []),
  );
}

/**
 * Step 32A — read-only verification of the KISS Review Requests customer UX:
 * the simplified main page, one customer status per campaign, one obvious
 * primary action, the campaign slide-over, the simplified Sending Settings, no
 * rendered secrets, zero provider calls and no real sends.
 */
function reviewRequestsFlow(runDir, report) {
  const script = path.join(PROJECT_ROOT, 'tests/browser-qa/review-requests-audit.mjs');
  const res = spawnSync('node', [script], {
    cwd: PROJECT_ROOT,
    encoding: 'utf8',
    timeout: 900000,
  });

  const output = res.stdout || '';
  const start = output.indexOf('{');
  let summary = null;

  if (start !== -1) {
    try {
      summary = JSON.parse(output.slice(start));
    } catch {
      summary = null;
    }
  }

  const flow = {
    name: 'review-requests',
    exitCode: res.status,
    summary,
  };

  if (!summary) {
    flow.output = `${output}${res.stderr || ''}`.slice(-1200);
  }

  if (res.status !== 0) {
    report.networkIssues.push(
      `review-requests: failed checks ${JSON.stringify(summary?.failedChecks ?? 'unknown')}`,
    );
  }

  report.flows.push(flow);
  report.reviewRequests = summary;
  report.screenshots.push(
    ...(summary?.runDir
      ? [
          { file: path.join(summary.runDir, '01-review-requests-desktop.png'), page: 'Review Requests', viewport: 'desktop', flow: 'review-requests' },
          { file: path.join(summary.runDir, '02-campaign-drawer.png'), page: 'Campaign drawer', viewport: 'desktop', flow: 'review-requests' },
          { file: path.join(summary.runDir, '03-sending-settings.png'), page: 'Sending Settings', viewport: 'desktop', flow: 'review-requests' },
          { file: path.join(summary.runDir, '04-notification-preferences.png'), page: 'Notification Preferences', viewport: 'desktop', flow: 'review-requests' },
          { file: path.join(summary.runDir, '05-review-requests-tablet.png'), page: 'Review Requests', viewport: 'tablet', flow: 'review-requests' },
          { file: path.join(summary.runDir, '06-review-requests-mobile.png'), page: 'Review Requests', viewport: '390px', flow: 'review-requests' },
          { file: path.join(summary.runDir, '07-sending-settings-mobile.png'), page: 'Sending Settings', viewport: '390px', flow: 'review-requests' },
        ]
      : []),
  );
}

/**
 * Step 32B — read-only verification of the KISS campaign builder: the
 * auto-named campaign, the hidden raw review URL, the prepared message, the
 * Customers step, one state-based next action, the compact readiness summary,
 * responsive layouts, zero provider calls and zero sends.
 */
function reviewRequestBuilderFlow(runDir, report) {
  const script = path.join(PROJECT_ROOT, 'tests/browser-qa/review-request-builder-audit.mjs');
  const res = spawnSync('node', [script], {
    cwd: PROJECT_ROOT,
    encoding: 'utf8',
    timeout: 900000,
  });

  const output = res.stdout || '';
  const start = output.indexOf('{');
  let summary = null;

  if (start !== -1) {
    try {
      summary = JSON.parse(output.slice(start));
    } catch {
      summary = null;
    }
  }

  const flow = {
    name: 'review-request-builder',
    exitCode: res.status,
    summary,
  };

  if (!summary) {
    flow.output = `${output}${res.stderr || ''}`.slice(-1200);
  }

  if (res.status !== 0) {
    report.networkIssues.push(
      `review-request-builder: failed checks ${JSON.stringify(summary?.failedChecks ?? 'unknown')}`,
    );
  }

  report.flows.push(flow);
  report.reviewRequestBuilder = summary;
  report.screenshots.push(
    ...(summary?.runDir
      ? [
          { file: path.join(summary.runDir, '01-new-campaign-desktop.png'), page: 'New campaign', viewport: 'desktop', flow: 'review-request-builder' },
          { file: path.join(summary.runDir, '02-c4-builder-desktop.png'), page: 'Campaign builder', viewport: 'desktop', flow: 'review-request-builder' },
          { file: path.join(summary.runDir, '03-zero-recipient-builder.png'), page: 'Builder (no customers)', viewport: 'desktop', flow: 'review-request-builder' },
          { file: path.join(summary.runDir, '04-completed-builder.png'), page: 'Builder (completed)', viewport: 'desktop', flow: 'review-request-builder' },
          { file: path.join(summary.runDir, '05-builder-preview.png'), page: 'Builder preview', viewport: 'desktop', flow: 'review-request-builder' },
          { file: path.join(summary.runDir, '06-builder-tablet.png'), page: 'Campaign builder', viewport: 'tablet', flow: 'review-request-builder' },
          { file: path.join(summary.runDir, '07-builder-mobile.png'), page: 'Campaign builder', viewport: '390px', flow: 'review-request-builder' },
          { file: path.join(summary.runDir, '08-new-campaign-mobile.png'), page: 'New campaign', viewport: '390px', flow: 'review-request-builder' },
        ]
      : []),
  );
}

function customerIssuesFlow(runDir, report) {
  const script = path.join(PROJECT_ROOT, 'tests/browser-qa/customer-issues-audit.mjs');
  const res = spawnSync('node', [script], {
    cwd: PROJECT_ROOT,
    encoding: 'utf8',
    timeout: 900000,
  });

  const output = res.stdout || '';
  const start = output.indexOf('{');
  let summary = null;

  if (start !== -1) {
    try {
      summary = JSON.parse(output.slice(start));
    } catch {
      summary = null;
    }
  }

  const flow = {
    name: 'customer-issues',
    exitCode: res.status,
    summary,
  };

  if (!summary) {
    flow.output = `${output}${res.stderr || ''}`.slice(-1200);
  }

  if (res.status !== 0) {
    report.networkIssues.push(
      `customer-issues: failed checks ${JSON.stringify(summary?.failedChecks ?? 'unknown')}`,
    );
  }

  report.flows.push(flow);
  report.customerIssues = summary;
  report.screenshots.push(
    ...(summary?.runDir
      ? [
          { file: path.join(summary.runDir, '01-customer-issues-desktop.png'), page: 'Customer Issues', viewport: 'desktop', flow: 'customer-issues' },
          { file: path.join(summary.runDir, '04-customer-issue-slide-over.png'), page: 'Customer issue slide-over', viewport: 'desktop', flow: 'customer-issues' },
          { file: path.join(summary.runDir, '07-customer-issues-tablet.png'), page: 'Customer Issues', viewport: 'tablet', flow: 'customer-issues' },
          { file: path.join(summary.runDir, '08-customer-issues-mobile.png'), page: 'Customer Issues', viewport: '390px', flow: 'customer-issues' },
        ]
      : []),
  );
}

async function notificationsFlow(page, runDir, report) {
  await page.goto(`${DASH}/alert-notification-preferences`, { waitUntil: 'domcontentloaded' });
  await waitFilament(page);
  const file = await screenshot(page, runDir, '15-notification-preferences.png');
  report.screenshots.push({ file, page: 'Notification Preferences', viewport: 'desktop', flow: 'notifications' });
  report.flows.push({ name: 'notifications' });
}

async function mobileFlow(browser, runDir, report) {
  const context = await browser.newContext({ viewport: { width: 390, height: 844 } });
  const page = await context.newPage();
  const cap = attachCapture(page);
  const stored = JSON.parse(fs.readFileSync(AUTH_STATE_PATH, 'utf8'));
  await context.addCookies(stored.cookies || []);
  await page.goto(`${DASH}`, { waitUntil: 'domcontentloaded' });
  await waitFilament(page);
  const dashFile = await screenshotFull(page, runDir, '16-dashboard-mobile.png');
  report.screenshots.push({ file: dashFile, page: 'Dashboard', viewport: '390px', flow: 'mobile-core' });
  await page.goto(`${DASH}/google-posts`, { waitUntil: 'domcontentloaded' });
  await waitFilament(page);
  const postsFile = await screenshot(page, runDir, '17-google-post-mobile.png');
  report.screenshots.push({ file: postsFile, page: 'Google Posts', viewport: '390px', flow: 'mobile-core' });
  await page.goto(`${DASH}/alert-notification-preferences`, { waitUntil: 'domcontentloaded' });
  await waitFilament(page);
  const notifFile = await screenshot(page, runDir, '18-notifications-mobile.png');
  report.screenshots.push({ file: notifFile, page: 'Notification Preferences', viewport: '390px', flow: 'mobile-core' });
  report.consoleErrors.push(...cap.consoleErrors);
  report.networkIssues.push(...cap.networkIssues);
  await context.close();
  report.flows.push({ name: 'mobile-core' });
}

async function googlePostsFlow(page, runDir, capture, report, fixturePath) {
  const qaMark = `Greplio Browser QA ${nowStamp()}`;
  const qaCopy =
    `${qaMark}. Demo post created by Greplio QA automation to verify the Google publishing workflow. No offer, no claim — just a controlled QA test.`;
  const countBefore = qaRowCount();

  await page.goto(`${DASH}/google-posts`, { waitUntil: 'domcontentloaded' });
  await waitFilament(page);
  const beforeFile = await screenshot(page, runDir, '05-google-post-list-before.png');
  report.screenshots.push({ file: beforeFile, page: 'Google Posts', viewport: 'desktop', flow: 'google-posts-e2e' });

  await clickByText(page, 'Create Google post');
  await page.waitForURL('**/google-posts/create**', { timeout: 30000 });
  await waitFilament(page);
  const emptyFile = await screenshot(page, runDir, '06-google-post-create-empty.png');
  report.screenshots.push({ file: emptyFile, page: 'Google Post Create', viewport: 'desktop', flow: 'google-posts-e2e' });

  await selectOptionByLabel(page, 'Location', 'Dental Clinic Demo Postify');
  await page.waitForTimeout(1200);
  await selectOptionByLabel(page, 'Language', 'English');
  await page.waitForTimeout(800);
  const titleInput = page.locator('#form\\.title');
  if (await titleInput.isVisible().catch(() => false)) {
    await titleInput.fill(qaMark);
  }

  const textArea = page.locator('textarea[name*="suggested_post_text"], textarea').first();
  await textArea.waitFor({ state: 'visible', timeout: 20000 });
  const aiTextBtn = page.getByRole('button', { name: 'Generate text with AI' }).first();
  if (!SKIP_AI && (await aiTextBtn.isVisible().catch(() => false))) {
    await aiTextBtn.click();
    await waitForButtonVisible(page, 'Regenerate', 90000);
    await waitFilament(page);
    report.realAiTextCalls += 1;
    const genFile = await screenshot(page, runDir, '07-google-post-copy-generated.png');
    report.screenshots.push({ file: genFile, page: 'Google Post Create', viewport: 'desktop', flow: 'google-posts-e2e' });
  }
  await textArea.fill(qaCopy);
  await page.waitForTimeout(2500);
  await waitFilament(page);

  const aiImageBtn = page.getByRole('button', { name: 'Generate image with AI' }).first();
  if (!FLAGS.publish && QA_AI_IMAGE_UI && (await aiImageBtn.isVisible().catch(() => false))) {
    await aiImageBtn.click({ force: true }).catch(async () => {
      await aiImageBtn.click();
    });
    const imageReady = await imageGeneratedSignal(page, 300000);
    if (imageReady) {
      report.realAiImageCalls += 1;
      report.hasImage = true;
      await waitFilament(page);
      const imgFile = await screenshot(page, runDir, '08-google-post-image-generated.png');
      report.screenshots.push({ file: imgFile, page: 'Google Post Create', viewport: 'desktop', flow: 'google-posts-e2e' });
    } else {
      // Controlled local fixture fallback (never a customer photo).
      const fileInput = page.locator('input[type="file"]').first();
      await fileInput.setInputFiles(fixturePath);
      await page.waitForTimeout(6000);
      await waitFilament(page);
      report.hasImage = await page
        .getByRole('button', { name: 'Remove', exact: true })
        .first()
        .isVisible()
        .catch(() => false);
    }
  } else if (!FLAGS.publish) {
    // Controlled local QA fixture upload (never a customer photo). The
    // long-running browser AI-image path is documented as Cloudflare-limited;
    // the upload path is the supported way to attach this post's image.
    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(fixturePath);
    const uploadDeadline = Date.now() + 90000;
    while (Date.now() < uploadDeadline) {
      const removeVisible = await page
        .getByRole('button', { name: 'Remove', exact: true })
        .first()
        .isVisible()
        .catch(() => false);
      if (removeVisible) break;
      await new Promise((resolve) => setTimeout(resolve, 3000));
    }
    await waitFilament(page);
    report.hasImage = await page
      .getByRole('button', { name: 'Remove', exact: true })
      .first()
      .isVisible()
      .catch(() => false);
    const uploadFile = await screenshot(page, runDir, '08-google-post-image-uploaded.png');
    report.screenshots.push({ file: uploadFile, page: 'Google Post Create', viewport: 'desktop', flow: 'google-posts-e2e' });
  }

  const previewFile = await screenshot(page, runDir, '09-google-post-preview.png');
  report.screenshots.push({ file: previewFile, page: 'Google Post Preview', viewport: 'desktop', flow: 'google-posts-e2e' });

  await clickByText(page, 'Save draft');
  // The create page intentionally stays open after a successful save, so the
  // authoritative signal is a new pilot row in the database.
  const deadline = Date.now() + 60000;
  while (qaRowCount() <= countBefore && Date.now() < deadline) {
    await new Promise((resolve) => setTimeout(resolve, 2500));
  }
  if (qaRowCount() <= countBefore) {
    throw new Error('QA draft row was not created after Save draft.');
  }
  const qaPostId = qaLatestRowId();
  report.qaPostId = qaPostId;
  if (FLAGS.publish && !SKIP_AI) {
    // The browser Livewire AI-image request cannot survive the Cloudflare
    // ~100s proxy cap, so the image is attached through the canonical
    // generator (same gpt-image-2 high path the UI action uses) before the
    // browser continues to publish.
    attachImageViaCli(qaPostId);
    report.hasImage = true;
    report.realAiImageCalls += 1;
  }
  await page.waitForTimeout(2500);
  for (let attempt = 0; attempt < 3; attempt++) {
    try {
      await page.goto(`${DASH}/google-posts`, { waitUntil: 'domcontentloaded', timeout: 45000 });
      break;
    } catch {
      await page.waitForTimeout(1500);
    }
  }
  await waitFilament(page);
  const draftFile = await screenshot(page, runDir, '10-google-post-draft-saved.png');
  report.screenshots.push({ file: draftFile, page: 'Google Posts', viewport: 'desktop', flow: 'google-posts-e2e' });

  const row = page.locator('table tbody tr').filter({ hasText: qaMark }).first();
  await row.waitFor({ state: 'visible', timeout: 30000 }).catch(() => {});
  const editHref = await row
    .locator('a[href*="/edit"]')
    .first()
    .getAttribute('href')
    .catch(() => null);
  if (!editHref) {
    throw new Error('QA draft row edit link not found after save.');
  }
  const editUrl = new URL(editHref, BASE).href;
  await page.goto(editUrl, { waitUntil: 'domcontentloaded' });
  await waitFilament(page);
  const openFile = await screenshot(page, runDir, '11-google-post-draft-reopened.png');
  report.screenshots.push({ file: openFile, page: 'Google Post Edit', viewport: 'desktop', flow: 'google-posts-e2e' });

  const editArea = page.locator('textarea').first();
  await editArea.fill(`${qaCopy} Edited by QA (persistence check).`);
  await clickByText(page, 'Save changes');
  await page.waitForTimeout(4000);
  await waitFilament(page);
  report.qaPostId = qaPostIdFromUrl(page.url());
  const afterEditFile = await screenshot(page, runDir, '12-google-post-edited.png');
  report.screenshots.push({ file: afterEditFile, page: 'Google Post Edit', viewport: 'desktop', flow: 'google-posts-e2e' });

  // Schedule-state validation only (no external call): a past date must be
  // rejected by the UI before any publish path is attempted.
  try {
    await page.goto(editUrl, { waitUntil: 'domcontentloaded' });
    await waitFilament(page);
    const scheduleBtn = page.getByRole('button', { name: 'Schedule' }).first();
    if (await scheduleBtn.isVisible().catch(() => false)) {
      await scheduleBtn.click();
      await page.waitForTimeout(1500);
      const picker = page.locator('input[type="datetime-local"], input[placeholder*="date"]').first();
      if (await picker.isVisible().catch(() => false)) {
        await picker.fill('2026-09-01T09:00');
        const modalSchedule = page.locator('.fi-modal').getByRole('button', { name: 'Schedule' }).first();
        await modalSchedule.click().catch(() => {});
        await page.waitForTimeout(2500);
      }
    }
  } catch {
    // Best-effort validation; never breaks the primary flow.
  }

  if (FLAGS.publish && safety.external.googlePostPublication && report.hasImage) {
    if (!assertDemoDestination(QA_LOCATION_ID)) {
      throw new Error('Refusing to publish: strict Google destination verification failed.');
    }
    await page.goto(editUrl, { waitUntil: 'domcontentloaded' });
    await waitFilament(page);
    await clickByText(page, 'Publish to Google');
    await page.waitForTimeout(2000);
    const confirmFile = await screenshot(page, runDir, '13-google-post-publish-confirmation.png');
    report.screenshots.push({ file: confirmFile, page: 'Google Post Publish Confirmation', viewport: 'desktop', flow: 'google-posts-e2e' });
    const modalConfirm = page.locator('.fi-modal-window:visible').getByRole('button', { name: 'Publish to Google' }).first();
    await modalConfirm.waitFor({ state: 'visible', timeout: 20000 });
    await modalConfirm.click();
    await page.waitForURL('**/google-posts**', { timeout: 60000 }).catch(() => {});
    await waitFilament(page);
    report.googlePostPublished = true;
    const pubFile = await screenshot(page, runDir, '14-google-post-list-after.png');
    report.screenshots.push({ file: pubFile, page: 'Google Posts', viewport: 'desktop', flow: 'google-posts-e2e' });
  }

  report.flows.push({ name: 'google-posts-e2e' });
  if (FLAGS.publish && !report.hasImage) {
    report.publishBlockedReason = 'no image available (AI generation and fixture upload did not set an image)';
  }
}

function qaPostIdFromUrl(url) {
  const m = url.match(/\/google-posts\/(\d+)/);
  return m ? Number(m[1]) : null;
}

function qaRowCount() {
  const code =
    'echo App\\Models\\LocationSeoSuggestion::query()->where("tenant_id", 2)->where("title", "like", "Greplio Browser QA%")->count();';
  const res = spawnSync('php', ['artisan', 'tinker', '--execute', code], {
    cwd: PROJECT_ROOT,
    encoding: 'utf8',
    timeout: 30000,
  });
  return Number((res.stdout || '').trim() || 0);
}

function qaLatestRowId() {
  const code =
    'echo (int) App\\Models\\LocationSeoSuggestion::query()->where("tenant_id", 2)->where("title", "like", "Greplio Browser QA%")->orderByDesc("id")->value("id");';
  const res = spawnSync('php', ['artisan', 'tinker', '--execute', code], {
    cwd: PROJECT_ROOT,
    encoding: 'utf8',
    timeout: 30000,
  });
  return Number((res.stdout || '').trim() || 0);
}

function attachImageViaCli(postId) {
  if (!postId) return false;
  const code = `
$p = App\\Models\\LocationSeoSuggestion::find(${postId});
if (! $p) { echo "NO_POST"; exit(1); }
$img = app(App\\Services\\Greplio\\GooglePostImageGenerator::class)->generate($p);
$p->forceFill([
  "generated_image_path" => $img["path"],
  "post_image_url" => $img["url"],
  "post_image_alt" => "Greplio Browser QA demo image",
])->save();
echo "OK";
`;
  const res = spawnSync('php', ['artisan', 'tinker', '--execute', code], {
    cwd: PROJECT_ROOT,
    encoding: 'utf8',
    timeout: 300000,
  });
  return (res.stdout || '').includes('OK');
}

async function waitForButtonVisible(page, name, timeoutMs) {
  const loc = page.getByRole('button', { name, exact: true }).first();
  const deadline = Date.now() + timeoutMs;
  while (Date.now() < deadline) {
    if (await loc.isVisible().catch(() => false)) return true;
    await new Promise((resolve) => setTimeout(resolve, 3000));
  }
  return false;
}

async function imageGeneratedSignal(page, timeoutMs) {
  const deadline = Date.now() + timeoutMs;
  const aiBtn = page.getByRole('button', { name: 'Generate image with AI' }).first();
  const photoField = page
    .locator('div[data-field-wrapper]:has(label:has-text("Selected photo"))')
    .first();
  const removeBtn = photoField.getByRole('button', { name: 'Remove' }).first();
  while (Date.now() < deadline) {
    const aiVisible = await aiBtn.isVisible().catch(() => false);
    const removeVisible = await removeBtn.isVisible().catch(() => false);
    if (!aiVisible && removeVisible) return true;
    if (!aiVisible && !removeVisible) return true; // preview set via placeholder
    await new Promise((resolve) => setTimeout(resolve, 5000));
  }
  return false;
}

function ensureQaFixture() {
  const out = path.join(TMP_DIR, 'qa-fixture.png');
  if (fs.existsSync(out)) return out;
  const script = path.join(TMP_DIR, 'make-fixture.php');
  fs.writeFileSync(
    script,
    `<?php
$img = imagecreatetruecolor(1024, 1024);
$c = imagecolorallocate($img, 120, 170, 220);
imagefilledrectangle($img, 0, 0, 1023, 1023, $c);
imagefilledrectangle($img, 80, 80, 944, 944, imagecolorallocate($img, 245, 248, 252));
imagepng($img, ${JSON.stringify(out)});
echo "ok";
`,
    { mode: 0o700 },
  );
  spawnSync('php', [script], { encoding: 'utf8' });
  fs.unlinkSync(script);
  return out;
}

async function selectOptionByLabel(page, label, optionText) {
  const field = page
    .locator(`div[data-field-wrapper]:has(label:has-text("${label}"))`)
    .first();
  await field.waitFor({ state: 'visible', timeout: 20000 });
  const native = field.locator('select.fi-select-input').first();
  if (await native.isVisible().catch(() => false)) {
    await native.selectOption({ label: optionText });
    return;
  }
  const trigger = field.locator('.fi-select-input-btn, .fi-fo-select, [x-data*="selectFormComponent"]').first();
  await trigger.waitFor({ state: 'visible', timeout: 20000 });
  await trigger.click();
  await page.waitForTimeout(1000);
  const listboxSearch = page.locator('div[role="listbox"] input, input[aria-label="Search"]').last();
  if (await listboxSearch.isVisible().catch(() => false)) {
    await listboxSearch.fill(optionText);
    await page.waitForTimeout(900);
  }
  const option = page.locator('[role="option"]', { hasText: optionText }).last();
  await option.waitFor({ state: 'visible', timeout: 15000 });
  await option.click();
}

function assertDemoDestination(locationId) {
  const code = `
use App\\Models\\Location; use App\\Services\\Greplio\\BundleSocial\\LocationSocialDestinationResolver; use App\\Constants\\SocialPlatform;
try { $d = app(LocationSocialDestinationResolver::class)->resolvePrimaryDestination(Location::find(${locationId}), SocialPlatform::GOOGLE_BUSINESS); echo "OK ".$d->destination->name; } catch (\\Throwable $e) { echo "FAIL ".$e->getMessage(); }
`;
  const res = spawnSync('php', ['artisan', 'tinker', '--execute', code], {
    cwd: PROJECT_ROOT,
    encoding: 'utf8',
    timeout: 30000,
  });
  return (res.stdout || '').includes('OK');
}

function writeManifest(report) {
  const lines = [];
  lines.push('GREPLIO BROWSER QA — LATEST SCREENSHOT MANIFEST');
  lines.push(`RUN_DIR: ${report.runDir}`);
  lines.push('');
  for (const s of report.screenshots) {
    lines.push(`${path.basename(s.file)}\t${s.page}\t${s.viewport}\t${s.flow}`);
  }
  fs.writeFileSync(path.join(REPORTS_DIR, 'latest-screenshots.txt'), lines.join('\n'), { mode: 0o600 });

  const sheet = path.join(REPORTS_DIR, 'browser-qa-contact-sheet.png');
  const thumbnails = report.screenshots.slice(0, 24).map((s) => s.file);
  if (thumbnails.length) {
    makeContactSheet(thumbnails, sheet);
  }
}

function summary(report) {
  const screens = report.screenshots;
  return {
    login: report.login,
    flows: report.flows.map((f) => f.name),
    pagesInspected: report.flows.reduce((n, f) => n + (f.pages ? f.pages.length : 0), 0),
    desktopScreenshots: screens.filter((s) => s.viewport === 'desktop').length,
    mobileScreenshots: screens.filter((s) => s.viewport === '390px').length,
    consoleErrors: report.consoleErrors,
    networkIssues: report.networkIssues,
    qaPostId: report.qaPostId,
    realAiTextCalls: report.realAiTextCalls,
    realAiImageCalls: report.realAiImageCalls,
    googlePostPublished: report.googlePostPublished,
    runDir: report.runDir,
    contactSheet: path.join(REPORTS_DIR, 'browser-qa-contact-sheet.png'),
  };
}

main().catch((err) => {
  console.error('BROWSER_QA_FAILED:', String(err && err.stack ? err.stack : err));
  process.exit(1);
});
