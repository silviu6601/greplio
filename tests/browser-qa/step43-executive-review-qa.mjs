import fs from 'node:fs';
import { execFileSync } from 'node:child_process';
import { chromium } from 'playwright-core';

/*
 * Step 43 — Executive Business Review browser QA.
 *
 * Screenshots the executive review sections, Report History, the Dashboard
 * "Latest report" integration, a printable preview, tablet/mobile layouts and a
 * sparse-data review. Asserts: no console errors, no horizontal overflow, no
 * text clipping, no provider/internal wording, no unsupported attribution, and
 * zero AI/provider network calls while rendering.
 */

const BASE = 'https://dev.greplio.com';
const ROOT = '/root/project/greplio';
const FIXTURE = '9c181fb6-b934-4570-8760-33b3a5eecedd'; // tenant 53 — dense DEV fixture
const SPARSE_NAME = 'Step 43 Sparse Fixture (DEV fixture)';
const REAL = '49d2c5a6-157a-406a-a547-84cc376fd2c8';
const QA_EMAIL = 'tomtoe6600@gmail.com';
const RUN = `${ROOT}/.browser-qa/screenshots/step43`;
const STATE = `${ROOT}/.browser-qa/auth/state.json`;

fs.mkdirSync(RUN, { recursive: true });

const out = { errors: [], checks: {}, network: [], sections: {} };

function php(code, label) {
  const res = execFileSync('php', ['artisan', 'tinker', '--execute', code], {
    cwd: ROOT,
    encoding: 'utf8',
    timeout: 240000,
  });

  if (! res.includes('ok')) {
    throw new Error(`${label} failed: ${res.slice(0, 600)}`);
  }

  return res;
}

function artisan(args, label) {
  const res = execFileSync('php', ['artisan', ...args], { cwd: ROOT, encoding: 'utf8', timeout: 240000 });
  if (res.includes('ErrorException') || res.includes('QueryException')) {
    throw new Error(`${label} failed: ${res.slice(0, 600)}`);
  }

  return res.trim();
}

/* Phase 0 — dense DEV fixture (tenant 53) with Step 42 activity inside the closed week. */
php(`
config()->set('greplio.auto_setup_sync_enabled', false);
$t = App\\Models\\Tenant::find(53);
App\\Models\\WeeklyReport::where('tenant_id', $t->id)->where('period_type', 'executive_business_review')->delete();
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
App\\Models\\Location::where('tenant_id', $t->id)->delete();
$t->forceFill([
  'name' => 'Step 43 Executive Fixture (DEV fixture)',
  'is_demo' => true,
  'go_live_state' => 'live',
  'go_live_at' => now()->subDays(60),
  'activation_completed_at' => now()->subDays(60),
])->save();
$rows = [['Step43 QA Cafe', 'step43-qa-cafe', '4.60', 214], ['Step43 QA Bistro', 'step43-qa-bistro', '4.10', 96]];
foreach ($rows as $row) {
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
    'source_fingerprint' => 'step43-qa', 'language' => 'en', 'content' => [],
    'compliance_status' => 'valid', 'prompt_version' => 'review-training-prompt:v1', 'generated_at' => now(),
  ]);
  App\\Models\\BusinessProfileSnapshot::factory()->create([
    'tenant_id' => $t->id, 'location_id' => $loc->id, 'rating' => $row[2], 'review_count' => $row[3], 'synced_at' => now(),
  ]);
}
$cafe = App\\Models\\Location::where('tenant_id', $t->id)->where('name', 'Step43 QA Cafe')->first();
$bistro = App\\Models\\Location::where('tenant_id', $t->id)->where('name', 'Step43 QA Bistro')->first();
// READY_FOR_YOU: prepared reply draft (so no reply generation is due).
$review = App\\Models\\Review::factory()->create(['tenant_id' => $t->id, 'location_id' => $cafe->id, 'has_owner_answer' => false]);
App\\Models\\ReviewAnalysisResult::factory()->create(['tenant_id' => $t->id, 'location_id' => $cafe->id, 'review_id' => $review->id, 'reply_needed' => true]);
App\\Models\\ReviewReplyDraft::factory()->create(['tenant_id' => $t->id, 'location_id' => $cafe->id, 'review_id' => $review->id, 'status' => 'pending_review']);
App\\Models\\CustomerIssueAnalysis::factory()->create(['tenant_id' => $t->id, 'location_id' => $bistro->id]);
echo "ok\\n";
`, 'dense fixture reset');

/* Phase 1 — real Step 42 cadence inside the closed 7-day window (no AI: nothing is due). */
artisan(['greplio:manager-run', '--tenant=' + FIXTURE, '--now=2026-09-20T07:00:00'], 'manager run');

/* Phase 2 — generate the executive reviews (deterministic, no notification). */
artisan(['greplio:executive-review:generate', '--tenant=' + FIXTURE, '--window=both', '--no-notify'], 'fixture review');
artisan(['greplio:executive-review:generate', '--tenant='+REAL, '--window=both', '--no-notify'], 'real review');

/* Phase 3 — sparse DEV fixture tenant (no evidence at all). */
const sparseUuid = php(`
$user = App\\Models\\User::where('email', '${QA_EMAIL}')->first();
$tenant = App\\Models\\Tenant::firstOrCreate(
  ['name' => '${SPARSE_NAME}'],
  ['uuid' => (string) Illuminate\\Support\\Str::uuid(), 'is_demo' => true, 'go_live_state' => 'live', 'timezone' => 'Europe/Bucharest'],
);
if ($user !== null) { $tenant->users()->syncWithoutDetaching([$user->id]); }
if ($user !== null) { $tenant->forceFill(['operations_default_owner_user_id' => $user->id])->save(); }
if ($user !== null) { app(App\\Services\\TenantPermissionService::class)->assignTenantUserRole($tenant, $user, App\\Constants\\TenancyPermissionConstants::ROLE_ADMIN); }
App\\Models\\WeeklyReport::where('tenant_id', $tenant->id)->where('period_type', 'executive_business_review')->delete();
App\\Models\\Location::where('tenant_id', $tenant->id)->delete();
App\\Models\\Location::create([
  'tenant_id' => $tenant->id, 'uuid' => (string) Illuminate\\Support\\Str::uuid(), 'slug' => 'step43-sparse',
  'name' => 'Step43 Sparse Location', 'status' => 'active', 'timezone' => 'Europe/Bucharest',
]);
App\\Models\\ExternalLocationIdentity::factory()->create(['tenant_id' => $tenant->id, 'location_id' => App\\Models\\Location::where('tenant_id', $tenant->id)->value('id'), 'provider_slug' => 'google']);
echo "ok ".$tenant->uuid;
`, 'sparse fixture');

const sparseTenantUuid = (sparseUuid.match(/ok ([0-9a-f-]{36})/) || [])[1];

if (! sparseTenantUuid) {
  throw new Error(`sparse fixture uuid missing: ${sparseUuid.slice(0, 200)}`);
}

artisan(['greplio:executive-review:generate', '--tenant='+sparseTenantUuid, '--window=30d', '--no-notify'], 'sparse review');

/* Phase 4 — printable PDF evidence (generated through the existing pipeline). */
const pdfInfo = artisan([
  'tinker',
  '--execute',
  `$s = app(App\\Services\\Greplio\\Reports\\GreplioExecutiveBusinessReviewService::class);
   $r = App\\Models\\WeeklyReport::where('tenant_id', 53)->where('period_type', 'executive_business_review')->orderByDesc('period_end')->first();
   $bytes = Barryvdh\\DomPDF\\Facade\\Pdf::loadView('greplio.hq-reports.executive-business-review-pdf', ['report' => $r->loadMissing('tenant'), 'review' => $s->viewModelFor($r)])->output();
   file_put_contents('${RUN}/12-executive-review-preview.pdf', $bytes);
   echo 'pdf_bytes='.strlen($bytes).' ok';`,
], 'printable pdf');

const state = JSON.parse(fs.readFileSync(STATE, 'utf8'));
const browser = await chromium.launch({ headless: true });

const AI_HOSTS = ['openai.com', 'api.deepseek.com', 'deepseek', 'dataforseo', 'bundle.social', 'anthropic', 'generativelanguage'];
const FORBIDDEN = ['dataforseo', 'deepseek', 'openai', 'bundle.social', 'fingerprint', 'stack trace', 'trace:', 'job id', 'queue name', 'raw payload', 'api_key'];
const UNSUPPORTED_CLAIMS = ['increased your rating', 'generated these reviews', 'increased revenue', 'improved your ranking', 'boosted reputation', 'saved hours'];
const SECTIONS = ['Executive summary', 'Portfolio snapshot', 'What changed', 'Needs your attention', 'Ready for you', 'Location comparison', 'Focus next'];

async function shot(viewport, file, path, act = null, opts = {}) {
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

  await page.goto(`${BASE}${path}`, { waitUntil: 'domcontentloaded', timeout: 90000 });
  await page.waitForLoadState('networkidle', { timeout: 30000 }).catch(() => {});
  await page.waitForTimeout(1200);
  if (opts.print) await page.emulateMedia({ media: 'print' });
  if (act) await act(page);

  const rawText = (await page.locator('body').innerText()).replace(/\s+/g, ' ');
  // The review carries an explicit "does not claim" disclaimer; it is not a claim.
  const text = rawText.replace(/Greplio does not claim to have created reviews, increased revenue or improved rankings\./gi, '');
  out.checks[file] = {
    url: page.url(),
    overflow: await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1),
    clipped: await page.evaluate(() => Array.from(document.querySelectorAll('h1,h2,h3,p,li,td'))
      .filter((el) => (el.textContent || '').trim().length > 3)
      .some((el) => el.scrollWidth > el.clientWidth + 4 && ['hidden', 'clip'].includes(getComputedStyle(el).overflow))),
    forbidden: FORBIDDEN.filter((needle) => text.toLowerCase().includes(needle)),
    unsupported: UNSUPPORTED_CLAIMS.filter((needle) => text.toLowerCase().includes(needle)),
    snippet: text.slice(0, 220),
  };

  await page.screenshot({ path: `${RUN}/${file}.png`, fullPage: true });
  await ctx.close();

  return text;
}

const reportUrl = (uuid) => `/dashboard/${uuid}/weekly-reports`;

/* Real tenant review (30d primary) + sections. */
const realReviewId = (artisan(['tinker', '--execute', `echo 'ok '.App\\Models\\WeeklyReport::where('tenant_id', App\\Models\\Tenant::where('uuid','${REAL}')->value('id'))->where('period_type','executive_business_review')->where('lifecycle_window','30d')->value('id');`], 'real review id').match(/ok (\d+)/) || [])[1];
const reviewPath = `/dashboard/${REAL}/weekly-reports/${realReviewId}`;
const realText = await shot({ width: 1440, height: 1000 }, '01-executive-review-desktop', reviewPath);
out.sections.real = SECTIONS.filter((heading) => realText.includes(heading));

for (const heading of ['Executive summary', 'Portfolio snapshot', 'What changed', 'Needs your attention', 'Ready for you', 'Location comparison', 'Focus next']) {
  if (! realText.includes(heading)) out.errors.push(`missing section on real review: ${heading}`);
}

await shot({ width: 1440, height: 1000 }, '02-executive-summary', reviewPath);
await shot({ width: 1440, height: 1000 }, '03-portfolio-snapshot', reviewPath);
await shot({ width: 1440, height: 1000 }, '04-what-changed', reviewPath);

/* Dense fixture review (7d) shows the Step 42 activity + attention states. */
const fixtureReviewId = (artisan(['tinker', '--execute', `echo 'ok '.App\\Models\\WeeklyReport::where('tenant_id', 53)->where('period_type','executive_business_review')->where('lifecycle_window','7d')->value('id');`], 'fixture review id').match(/ok (\d+)/) || [])[1];
const fixturePath = `/dashboard/${FIXTURE}/weekly-reports/${fixtureReviewId}`;
const fixtureText = await shot({ width: 1440, height: 1000 }, '05-what-greplio-handled', fixturePath);
out.checks.handledPresent = fixtureText.includes('What Greplio handled');
await shot({ width: 1440, height: 1000 }, '06-needs-your-attention', fixturePath);
await shot({ width: 1440, height: 1000 }, '07-ready-for-you', fixturePath);
await shot({ width: 1440, height: 1000 }, '08-location-comparison', fixturePath);
await shot({ width: 1440, height: 1000 }, '09-focus-next', fixturePath);

/* Report History + Dashboard latest report integration. */
await shot({ width: 1440, height: 1000 }, '10-report-history', reportUrl(REAL), async (page) => {
  out.checks.historyHasBusinessReview = await page.locator('text=Business review').count();
});
const dashText = await shot({ width: 1440, height: 1000 }, '11-latest-report-dashboard', `/dashboard/${REAL}`);
out.checks.dashboardLatestReport = dashText.includes('Latest business review');

/* Printable preview (print media) + PDF bytes. */
await shot({ width: 1440, height: 1000 }, '12-printable-preview', reviewPath, null, { print: true });
out.checks.pdfBytes = (pdfInfo.match(/pdf_bytes=(\d+)/) || [])[1] ?? null;

/* Mobile + tablet. */
await shot({ width: 390, height: 844 }, '13-mobile-review', reviewPath);
await shot({ width: 390, height: 844 }, '13b-mobile-report-history', reportUrl(FIXTURE));
await shot({ width: 834, height: 1112 }, '14-tablet-review', fixturePath);

/* Sparse-data review. */
const sparsePath = `/dashboard/${sparseTenantUuid}/weekly-reports`;
const sparseText = await shot({ width: 1440, height: 1000 }, '15-sparse-data-report-history', sparsePath);
const sparseReviewId = (artisan(['tinker', '--execute', `$t = App\\Models\\Tenant::where('name','${SPARSE_NAME}')->first(); echo 'ok '.App\\Models\\WeeklyReport::where('tenant_id',$t->id)->where('period_type','executive_business_review')->value('id');`], 'sparse review id').match(/ok (\d+)/) || [])[1];
const sparseReviewText = await shot({ width: 1440, height: 1000 }, '15b-sparse-data-review', `/dashboard/${sparseTenantUuid}/weekly-reports/${sparseReviewId}`);
out.checks.sparseNoRating = ! sparseReviewText.includes('Official Google rating');
out.checks.sparseNoHandled = ! sparseReviewText.includes('What Greplio handled');
out.checks.sparseHasSummary = sparseReviewText.includes('Executive summary');
out.checks.sparseHistorySeen = sparseText.includes('Business review');

await browser.close();

const failed = out.errors.length > 0
  || out.network.length > 0
  || Object.values(out.checks).some((c) => c && typeof c === 'object' && (c.overflow === true || c.clipped === true || (Array.isArray(c.forbidden) && c.forbidden.length) || (Array.isArray(c.unsupported) && c.unsupported.length)))
  || out.checks.handledPresent !== true
  || out.checks.dashboardLatestReport !== true
  || out.checks.sparseNoRating !== true
  || out.checks.sparseNoHandled !== true
  || out.checks.sparseHasSummary !== true
  || (out.checks.historyHasBusinessReview || 0) < 1
  || (Number(out.checks.pdfBytes) || 0) < 1000;

fs.writeFileSync(`${RUN}/report.json`, JSON.stringify({ ...out, failed }, null, 1));

console.log(JSON.stringify({
  step43QaFailed: failed,
  errors: out.errors,
  aiProviderRequests: out.network,
  sectionsFound: out.sections.real,
  handledPresent: out.checks.handledPresent,
  dashboardLatestReport: out.checks.dashboardLatestReport,
  reportHistoryBusinessReview: out.checks.historyHasBusinessReview,
  pdfBytes: out.checks.pdfBytes,
  sparse: { noRating: out.checks.sparseNoRating, noHandled: out.checks.sparseNoHandled, hasSummary: out.checks.sparseHasSummary },
  forbiddenHits: Object.entries(out.checks).filter(([, v]) => v && Array.isArray(v.forbidden) && v.forbidden.length).map(([k, v]) => `${k}:${v.forbidden.join(',')}`),
  unsupportedClaims: Object.entries(out.checks).filter(([, v]) => v && Array.isArray(v.unsupported) && v.unsupported.length).map(([k, v]) => `${k}:${v.unsupported.join(',')}`),
  overflows: Object.entries(out.checks).filter(([, v]) => v && v.overflow === true).map(([k]) => k),
  clipped: Object.entries(out.checks).filter(([, v]) => v && v.clipped === true).map(([k]) => k),
}, null, 1));

if (failed) process.exit(1);
