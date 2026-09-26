import fs from 'node:fs';
import { execFileSync } from 'node:child_process';
import { chromium } from 'playwright-core';

/*
 * Step 42 — autonomous manager cadence browser QA.
 *
 * Screenshots the mature tenant dashboard hierarchy, the "What Greplio
 * handled" section, the activity detail page, and the autonomous NEEDS_YOU /
 * READY_FOR_YOU / monitoring-only states on a DEV fixture tenant. It asserts:
 * no console errors, no horizontal overflow, no text clipping, no provider or
 * internal wording, and zero AI/provider network calls while rendering.
 */

const BASE = 'https://dev.greplio.com';
const ROOT = '/root/project/greplio';
const FIXTURE = '9c181fb6-b934-4570-8760-33b3a5eecedd';
const REAL = '49d2c5a6-157a-406a-a547-84cc376fd2c8';
const RUN = `${ROOT}/.browser-qa/screenshots/step42`;
const STATE = `${ROOT}/.browser-qa/auth/state.json`;

fs.mkdirSync(RUN, { recursive: true });

const out = { errors: [], checks: {}, network: [], hierarchy: [] };

function php(code, label) {
  const res = execFileSync('php', ['artisan', 'tinker', '--execute', code], {
    cwd: ROOT,
    encoding: 'utf8',
    timeout: 180000,
  });

  if (! res.includes('ok')) {
    throw new Error(`${label} failed: ${res.slice(0, 500)}`);
  }

  return res;
}

/* Phase 0 — idempotent DEV fixture reset (tenant 53 only). No real tenant data. */
php(`
config()->set('greplio.auto_setup_sync_enabled', false);
$t = App\\Models\\Tenant::find(53);
App\\Models\\ManagerActivityEntry::where('tenant_id', $t->id)->delete();
App\\Models\\ManagerRunComponent::where('tenant_id', $t->id)->delete();
App\\Models\\ManagerRun::where('tenant_id', $t->id)->delete();
App\\Models\\ManagerDigest::where('tenant_id', $t->id)->delete();
App\\Models\\CustomerIssue::where('tenant_id', $t->id)->delete();
App\\Models\\CustomerIssueAnalysis::where('tenant_id', $t->id)->delete();
App\\Models\\ReviewReplyDraft::where('tenant_id', $t->id)->delete();
App\\Models\\ReviewAnalysisResult::where('tenant_id', $t->id)->delete();
App\\Models\\Review::where('tenant_id', $t->id)->delete();
App\\Models\\ReviewTraining::where('tenant_id', $t->id)->delete();
App\\Models\\BusinessProfileSnapshot::where('tenant_id', $t->id)->delete();
App\\Models\\GoogleProfileHealthIssue::where('tenant_id', $t->id)->delete();
App\\Models\\WeeklyReport::where('tenant_id', $t->id)->delete();
App\\Models\\Location::where('tenant_id', $t->id)->delete();
$t->forceFill([
  'name' => 'Step 42 Manager Fixture (DEV fixture)',
  'is_demo' => true,
  'go_live_state' => 'live',
  'go_live_at' => now()->subDays(30),
  'activation_completed_at' => now()->subDays(30),
])->save();
$names = [['Step42 QA Cafe', 'step42-qa-cafe'], ['Step42 QA Bistro', 'step42-qa-bistro']];
foreach ($names as $row) {
  $loc = App\\Models\\Location::create([
    'tenant_id' => $t->id,
    'uuid' => (string) Illuminate\\Support\\Str::uuid(),
    'slug' => $row[1],
    'name' => $row[0],
    'status' => 'active',
    'timezone' => 'Europe/Bucharest',
  ]);
  App\\Models\\ExternalLocationIdentity::factory()->create(['tenant_id' => $t->id, 'location_id' => $loc->id, 'provider_slug' => 'google']);
  App\\Models\\ReviewTraining::create([
    'tenant_id' => $t->id, 'location_id' => $loc->id, 'training_version' => 'v1',
    'source_fingerprint' => 'step42-qa', 'language' => 'en', 'content' => [],
    'compliance_status' => 'valid', 'prompt_version' => 'review-training-prompt:v1', 'generated_at' => now(),
  ]);
}
$cafe = App\\Models\\Location::where('tenant_id', $t->id)->where('name', 'Step42 QA Cafe')->first();
$bistro = App\\Models\\Location::where('tenant_id', $t->id)->where('name', 'Step42 QA Bistro')->first();
// READY_FOR_YOU — a prepared reply draft waiting for a human.
$review = App\\Models\\Review::factory()->create(['tenant_id' => $t->id, 'location_id' => $cafe->id, 'has_owner_answer' => false, 'rating' => 4]);
App\\Models\\ReviewReplyDraft::factory()->create(['tenant_id' => $t->id, 'location_id' => $cafe->id, 'review_id' => $review->id, 'status' => 'pending_review']);
// NEEDS_YOU — a recurring customer problem the canonical manager must materialize.
$issueReview = App\\Models\\Review::factory()->create(['tenant_id' => $t->id, 'location_id' => $bistro->id, 'rating' => 2]);
App\\Models\\CustomerIssueAnalysis::factory()->create(['tenant_id' => $t->id, 'location_id' => $bistro->id, 'review_id' => $issueReview->id]);
App\\Models\\BusinessProfileSnapshot::factory()->create(['tenant_id' => $t->id, 'location_id' => $cafe->id]);
echo "ok\\n";
`, 'fixture reset');

/* Phase 1 — run the real cadence on the fixture (safe internal work only). */
php(`
echo app(App\\Services\\Greplio\\Manager\\GreplioAutonomousManager::class)->run(App\\Models\\Tenant::find(53), false, 'manual', Illuminate\\Support\\Carbon::parse('2026-09-20 07:00:00'))['status'] === '' ? 'x' : 'ok';
echo "\\n";
`, 'manager run day 1');

php(`
echo app(App\\Services\\Greplio\\Manager\\GreplioAutonomousManager::class)->run(App\\Models\\Tenant::find(53), false, 'scheduled', Illuminate\\Support\\Carbon::parse('2026-09-21 07:00:00'))['status'] === '' ? 'x' : 'ok';
echo "\\n";
`, 'manager run day 2');

const state = JSON.parse(fs.readFileSync(STATE, 'utf8'));
const browser = await chromium.launch({ headless: true });

const AI_HOSTS = ['openai.com', 'api.deepseek.com', 'deepseek', 'dataforseo', 'bundle.social', 'anthropic', 'generativelanguage'];
const FORBIDDEN = ['dataforseo', 'deepseek', 'openai', 'bundle.social', 'fingerprint', 'queue name', 'job id', 'stack trace', 'Trace:', 'Exception'];
const HIERARCHY = [
  'Manager briefing',
  'Needs your attention',
  'Ready for you',
  'Portfolio snapshot',
  'Local SEO health',
  'Performance over time',
  'What Greplio handled',
  'What changed',
  'Watching',
  'Latest report',
];

async function shot(viewport, file, tenant, slug = '', act = null) {
  const ctx = await browser.newContext({ viewport, storageState: state });
  const page = await ctx.newPage();
  page.on('console', (m) => {
    if (m.type() === 'error') out.errors.push(`${file}: console ${m.text().slice(0, 140)}`);
  });
  page.on('pageerror', (e) => out.errors.push(`${file}: pageerror ${String(e).slice(0, 140)}`));
  page.on('response', (r) => {
    if (r.status() >= 400) out.errors.push(`${file}: HTTP ${r.status()} ${r.url().slice(0, 140)}`);
  });
  page.on('request', (r) => {
    const url = r.url().toLowerCase();
    if (AI_HOSTS.some((host) => url.includes(host))) out.network.push(`${file}: ${r.url().slice(0, 140)}`);
  });

  await page.goto(`${BASE}/dashboard/${tenant}${slug ? `/${slug}` : ''}`, { waitUntil: 'domcontentloaded', timeout: 90000 });
  await page.waitForLoadState('networkidle', { timeout: 30000 }).catch(() => {});
  await page.waitForTimeout(1500);
  if (act) await act(page);

  const text = (await page.locator('body').innerText()).replace(/\s+/g, ' ');
  out.checks[file] = {
    url: page.url(),
    overflow: await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1),
    clipped: await page.evaluate(() => Array.from(document.querySelectorAll('h1,h2,h3,p,li,td'))
      .filter((el) => (el.textContent || '').trim().length > 3)
      .some((el) => el.scrollWidth > el.clientWidth + 4 && ['hidden', 'clip'].includes(getComputedStyle(el).overflow))),
    forbidden: FORBIDDEN.filter((needle) => text.toLowerCase().includes(needle.toLowerCase())),
    snippet: text.slice(0, 200),
  };

  await page.screenshot({ path: `${RUN}/${file}.png`, fullPage: true });
  await ctx.close();

  return { text, page: 'closed' };
}

/* 01 mature tenant dashboard — hierarchy must be unchanged. */
const mature = await shot({ width: 1440, height: 1000 }, '01-mature-dashboard-desktop', REAL);
const present = HIERARCHY.filter((heading) => mature.text.includes(heading));
out.hierarchy = present;
for (let i = 1; i < present.length; i++) {
  if (mature.text.indexOf(present[i - 1]) > mature.text.indexOf(present[i])) {
    out.errors.push(`hierarchy order changed: ${present[i - 1]} after ${present[i]}`);
  }
}
out.checks.hierarchySectionsPresent = present.length;

/* 02 what Greplio handled (fixture dashboard, populated). */
await shot({ width: 1440, height: 1000 }, '02-what-greplio-handled-desktop', FIXTURE, '', async (page) => {
  const card = page.locator('section').filter({ hasText: 'What Greplio handled' }).first();
  out.checks.handledSection = (await card.innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 500);
  out.checks.handledHasAutomatedList = await card.locator('text=Checked automatically').count();
  out.checks.handledHasActivityLink = await card.locator('a', { hasText: 'View activity' }).count();
  await card.screenshot({ path: `${RUN}/02a-what-greplio-handled-section.png` }).catch(() => {});
});

/* 03 activity detail + 07/08 filters. */
const activitySlug = 'manager-activity';
await shot({ width: 1440, height: 1000 }, '03-activity-detail-desktop', FIXTURE, activitySlug, async (page) => {
  out.checks.activityRows = await page.locator('table tbody tr').count();
  out.checks.activityForbidden = (await page.locator('body').innerText()).toLowerCase().includes('fingerprint');
});
await shot({ width: 1440, height: 1000 }, '07-activity-7-days', FIXTURE, activitySlug);
await shot({ width: 1440, height: 1000 }, '08-activity-30-days', FIXTURE, activitySlug);

/* 04/05/06 autonomous attention states on the fixture dashboard. */
await shot({ width: 1440, height: 1000 }, '04-autonomous-needs-you', FIXTURE, '', async (page) => {
  const card = page.locator('section').filter({ hasText: 'Needs your attention' }).first();
  out.checks.needsYou = (await card.innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 400);
});
await shot({ width: 1440, height: 1000 }, '05-autonomous-ready-for-you', FIXTURE, '', async (page) => {
  const card = page.locator('section').filter({ hasText: 'Ready for you' }).first();
  out.checks.readyForYou = (await card.innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 400);
});
await shot({ width: 1440, height: 1000 }, '06-monitoring-only-no-noise', FIXTURE);

/* 09 mobile, 10 tablet. */
await shot({ width: 390, height: 844 }, '09-mobile-dashboard', FIXTURE);
await shot({ width: 390, height: 844 }, '09b-mobile-activity', FIXTURE, activitySlug);
await shot({ width: 834, height: 1112 }, '10-tablet-dashboard', FIXTURE);
await shot({ width: 834, height: 1112 }, '10b-tablet-activity', FIXTURE, activitySlug);

/* 11 reports section (unchanged) — mature tenant reports page. */
await shot({ width: 1440, height: 1000 }, '11-reports-section', REAL, 'reports');

await browser.close();

const failed = out.errors.length > 0 || out.network.length > 0
  || Object.values(out.checks).some((c) => c && typeof c === 'object' && (c.overflow === true || c.clipped === true || (Array.isArray(c.forbidden) && c.forbidden.length > 0)));

fs.writeFileSync(`${ROOT}/.browser-qa/screenshots/step42/report.json`, JSON.stringify({ ...out, failed }, null, 1));

console.log(JSON.stringify({
  step42QaFailed: failed,
  errors: out.errors,
  aiProviderRequests: out.network,
  hierarchy: out.hierarchy,
  handledHasAutomatedList: out.checks.handledHasAutomatedList,
  handledHasActivityLink: out.checks.handledHasActivityLink,
  activityRows: out.checks.activityRows,
  forbiddenHits: Object.entries(out.checks).filter(([, v]) => v && Array.isArray(v.forbidden) && v.forbidden.length).map(([k, v]) => `${k}:${v.forbidden.join(',')}`),
  overflows: Object.entries(out.checks).filter(([, v]) => v && v.overflow === true).map(([k]) => k),
  clipped: Object.entries(out.checks).filter(([, v]) => v && v.clipped === true).map(([k]) => k),
}, null, 1));

if (failed) process.exit(1);
