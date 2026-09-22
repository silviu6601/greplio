// Step 32B — read-only browser verification of the KISS campaign builder.
//
// Opens the canonical DEV campaign builder with the private QA session and
// checks that a business owner can build a review request without knowing
// SMTP, Twilio, templates, merge tags, review-link URLs or Greplio's internal
// state: the auto campaign name, the hidden raw review URL, the prepared
// message, the Customers step, the single state-based next action, the
// compact readiness summary, responsive layouts, zero provider calls and zero
// sends.
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { chromium } from 'playwright-core';
import { PROJECT_ROOT, SCREENSHOTS_DIR, ensureDirs, qaCredentials, screenshot, screenshotFull } from './common.mjs';

const BASE = 'https://dev.greplio.com';
const TENANT_UUID = '49d2c5a6-157a-406a-a547-84cc376fd2c8';
const DASH = `${BASE}/dashboard/${TENANT_UUID}`;
const CAMPAIGNS_URL = `${DASH}/review-request-campaigns`;
const CREATE_URL = `${CAMPAIGNS_URL}/create`;
const RUN_STAMP = new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '');
const RUN_DIR = path.join(SCREENSHOTS_DIR, `review-request-builder-${RUN_STAMP}`);
const PROVIDER_HOST_PATTERN = /(openai|deepseek|bundle\.social|dataforseo|twilio\.com|slack\.com|api\.mailgun|postmarkapp|amazonaws)/i;
const TECHNICAL_TERMS = ['SMTP', 'Twilio', 'Messaging Service SID', 'auth token', 'Mailer'];

ensureDirs();
fs.mkdirSync(RUN_DIR, { recursive: true, mode: 0o700 });

function step(message) {
  console.error(`[review-request-builder-audit] ${message}`);
}

const result = {
  url: CREATE_URL,
  capturedAt: new Date().toISOString(),
  runDir: RUN_DIR,
  checks: {},
  createPage: {},
  campaignPages: {},
  providerRequests: [],
  consoleErrors: [],
  networkIssues: [],
  screenshots: [],
  notes: [],
  db: null,
};

function tinkerJson(code) {
  const res = spawnSync('php', ['artisan', 'tinker', '--execute', code], {
    cwd: PROJECT_ROOT,
    encoding: 'utf8',
    timeout: 90000,
  });
  const output = (res.stdout || '').replace(/\s+/g, ' ');
  const marker = output.indexOf('QA_JSON:');

  if (marker === -1) {
    result.notes.push(`tinker failed: ${(res.stderr || '').slice(0, 200)}`);

    return null;
  }

  try {
    return JSON.parse(output.slice(marker + 'QA_JSON:'.length).trim());
  } catch (error) {
    result.notes.push(`tinker unparsable: ${String(error).slice(0, 160)}`);

    return null;
  }
}

/**
 * Real tenant expectations, produced by the application's own services.
 */
function databaseExpectations() {
  return tinkerJson(`
$user = App\\Models\\User::query()->where('email', 'tomtoe6600@gmail.com')->first();
auth()->login($user);
Filament\\Facades\\Filament::setCurrentPanel(Filament\\Facades\\Filament::getPanel('dashboard'));
$tenant = App\\Models\\Tenant::find(2);
Filament\\Facades\\Filament::setTenant($tenant);
$tenant->load('reviewRequestSendingSetting');
$service = app(App\\Services\\Greplio\\ReviewRequestCampaignCustomerStateService::class);
$campaigns = App\\Models\\ReviewRequestCampaign::query()->where('tenant_id', $tenant->id)->orderBy('id')->get();
$rows = [];

foreach ($campaigns as $campaign) {
    $summary = $service->builderSummary($campaign, $tenant);
    $rows[$campaign->name] = [
        'id' => $campaign->id,
        'status' => $campaign->status,
        'headline' => $summary['headline'],
        'primary' => $summary['primary']['label'],
        'blocker' => $summary['blocker']['action_label'] ?? null,
        'sent_count' => (int) $campaign->sent_count,
    ];
}

echo 'QA_JSON:'.json_encode([
    'tenant_id' => $tenant->id,
    'campaigns' => $rows,
    'sent_status_rows' => App\\Models\\ReviewRequestCampaignRecipient::query()
        ->where('tenant_id', $tenant->id)
        ->where('status', App\\Constants\\ReviewRequestRecipientStatus::SENT)
        ->count(),
    'first_location_name' => App\\Models\\Location::query()->where('tenant_id', $tenant->id)->orderBy('id')->value('name'),
]);
`);
}

async function loginFresh(browser) {
  const credentials = qaCredentials();
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  const page = await context.newPage();

  await page.goto(credentials.loginUrl, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.waitForTimeout(1200);
  await page.locator('input[type="email"], input[name="email"]').first().fill(credentials.email);
  await page.locator('input[type="password"]').first().fill(credentials.password);
  await page.locator('form button[type="submit"]').first().click();
  await page.waitForURL('**/dashboard/**', { timeout: 60000 }).catch(() => {});
  await page.waitForTimeout(2000);

  if (page.url().includes('/login')) {
    throw new Error('Fresh QA login failed.');
  }

  const cookies = await context.cookies();
  await context.close();

  return cookies;
}

async function waitFilament(page) {
  await page.waitForLoadState('networkidle', { timeout: 45000 }).catch(() => {});
  await page.waitForTimeout(900);
}

function attachCapture(page) {
  const consoleErrors = [];
  const providerRequests = [];
  const networkIssues = [];

  page.on('console', (msg) => {
    if (msg.type() === 'error') consoleErrors.push(msg.text().slice(0, 200));
  });
  page.on('request', (req) => {
    if (PROVIDER_HOST_PATTERN.test(req.url())) {
      providerRequests.push(`${req.method()} ${req.url().slice(0, 160)}`);
    }
  });
  page.on('response', (res) => {
    if (res.status() >= 500 && res.url().startsWith(BASE)) {
      networkIssues.push(`${res.status()} ${res.request().method()} ${res.url().slice(0, 120)}`);
    }
  });

  return { consoleErrors, providerRequests, networkIssues };
}

/**
 * Visible text + visible controls only: collapsed Advanced sections are
 * display:none, so they never appear here.
 */
async function visibleState(page) {
  return page.evaluate(() => {
    const isVisible = (node) => node.offsetParent !== null || node.getClientRects().length > 0;
    const buttons = Array.from(document.querySelectorAll('.fi-btn, button[type="submit"], a.fi-btn'));
    const visibleButtons = buttons
      .filter(isVisible)
      .map((button) => (button.innerText || '').replace(/\s+/g, ' ').trim())
      .filter((label) => label !== '');
    const primaryButtons = buttons
      .filter((button) => isVisible(button) && button.className.toString().includes('fi-color-primary'))
      .map((button) => (button.innerText || '').replace(/\s+/g, ' ').trim())
      .filter((label) => label !== '');

    return {
      text: (document.body.innerText || '').replace(/\s+/g, ' '),
      visibleButtons,
      primaryButtons,
      horizontalOverflow: document.documentElement.scrollWidth > document.documentElement.clientWidth + 2,
    };
  });
}

const checks = result.checks;
const failedChecks = [];

function record(name, passed, detail = null) {
  checks[name] = passed;

  if (! passed) failedChecks.push(detail ? `${name}: ${detail}` : name);
}

function campaignRow(name) {
  return (result.db?.campaigns ?? {})[name] ?? null;
}

/** Customer headlines render uppercase through CSS; compare case-insensitively. */
function includesLabel(text, label) {
  return typeof text === 'string' && typeof label === 'string'
    && text.toLowerCase().includes(label.toLowerCase());
}

async function main() {
  step('loading database expectations');
  result.db = databaseExpectations();

  const browser = await chromium.launch({ headless: true });
  const cookies = await loginFresh(browser);

  const desktop = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  await desktop.addCookies(cookies);
  const page = await desktop.newPage();
  const capture = attachCapture(page);

  step('opening the new campaign entry');
  await page.goto(CREATE_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);

  const createState = await visibleState(page);
  const createHtml = await page.content();

  result.createPage = {
    excerpt: createState.text.slice(0, 400),
    visibleButtons: createState.visibleButtons,
    primaryButtons: createState.primaryButtons,
  };

  record('create_sections', ['Campaign', 'Customers', 'Message'].every((label) => createState.text.includes(label)), createState.excerpt);
  record('create_single_primary', createState.primaryButtons.length === 1 && /Create Review Request/.test(createState.primaryButtons[0] ?? ''), createState.primaryButtons.join(' | '));
  record('create_no_technical_terms', ! TECHNICAL_TERMS.some((term) => createState.text.includes(term)), createState.excerpt);
  /*
   * The computed review URL lives in the hidden Livewire form state (it must,
   * so it can be saved), but it is never rendered: the visible flow shows the
   * review-link status instead.
   */
  record('create_no_raw_review_url', ! /writereview/.test(createState.text), 'raw review URL visible in the normal flow');
  record('create_prepared_message', createState.text.includes('Leave a review') && /Thank you for visiting|appreciate your honest feedback/.test(createState.text), createState.excerpt);
  record('create_message_not_editable_by_default', ! createState.text.includes('{{') && ! createState.text.includes('Message variables'), createState.excerpt);
  record('create_next_step_copy', createState.text.includes('Greplio creates the campaign first') || createState.text.includes('add the customers who gave permission'), createState.excerpt);
  record('create_no_step_cards', ! /1\. Create campaign|2\. Add leads|3\. Review and send/.test(createState.text));

  const createShot = await screenshot(page, RUN_DIR, '01-new-campaign-desktop.png');
  result.screenshots.push(createShot);

  step('opening the c4 builder (customers ready)');
  const c4 = campaignRow('c4');
  const c4Url = `${CAMPAIGNS_URL}/${c4?.id}/edit`;
  await page.goto(c4Url, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);

  const c4State = await visibleState(page);
  const c4Html = await page.content();

  result.campaignPages.c4 = {
    excerpt: c4State.text.slice(0, 400),
    primaryButtons: c4State.primaryButtons,
    visibleButtons: c4State.visibleButtons,
  };

  record('builder_step_order', ['Campaign', 'Google review link', 'Customers', 'Message', 'Review & send'].every((label) => c4State.text.includes(label)), c4State.excerpt);
  record('builder_review_link_ready', c4State.text.includes('Google review link') && c4State.text.includes('Ready ✓'));
  record('builder_no_raw_review_url', ! /writereview/.test(c4State.text), 'raw review URL visible in the builder');
  record('builder_no_technical_terms', ! TECHNICAL_TERMS.some((term) => c4State.text.includes(term)), c4State.excerpt);
  record('builder_summary_matches_truth', includesLabel(c4State.text, c4?.headline ?? 'Ready to send') && includesLabel(c4State.text, c4?.primary ?? 'Review & send'), `expected ${c4?.headline} / ${c4?.primary}`);
  record('builder_single_save_control', (c4State.visibleButtons.filter((label) => label.includes('Save')).length) === 1, JSON.stringify(c4State.visibleButtons));
  record('builder_single_preview_control', (c4State.visibleButtons.filter((label) => label === 'Preview').length) === 1, JSON.stringify(c4State.visibleButtons));
  record('builder_no_quick_actions', ! c4State.text.includes('Quick actions'));
  record('builder_reassurance_only_once', (c4State.text.match(/Requests are sent only to selected customers with permission\./g) ?? []).length === 1);
  record('builder_review_destination_hidden', ! c4State.text.includes('writereview'));

  const c4Shot = await screenshot(page, RUN_DIR, '02-c4-builder-desktop.png');
  result.screenshots.push(c4Shot);

  step('opening the zero-recipient campaign');
  const zeroRecipient = campaignRow('c2')
    ?? Object.values(result.db?.campaigns ?? {}).find((row) => row.status === 'draft' && row.sent_count === 0);
  const zeroUrl = `${CAMPAIGNS_URL}/${zeroRecipient?.id}/edit`;
  await page.goto(zeroUrl, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);

  const zeroState = await visibleState(page);
  result.campaignPages.zero = { excerpt: zeroState.text.slice(0, 400), primaryButtons: zeroState.primaryButtons };

  record('zero_recipient_needs_attention', includesLabel(zeroState.text, 'Needs attention') && zeroState.text.includes('No customers selected yet'), zeroState.excerpt);
  /* The "Review & send" section heading stays, but the only state CTA is Add customers. */
  record(
    'zero_recipient_primary_add_customers',
    zeroState.primaryButtons.length === 1
      && includesLabel(zeroState.primaryButtons[0] ?? '', 'Add customers')
      && ! zeroState.primaryButtons.some((label) => /Review & send/.test(label)),
    JSON.stringify(zeroState.primaryButtons),
  );

  const zeroShot = await screenshot(page, RUN_DIR, '03-zero-recipient-builder.png');
  result.screenshots.push(zeroShot);

  step('opening the completed campaign');
  const completed = campaignRow('C1') ?? campaignRow('c3');
  await page.goto(`${CAMPAIGNS_URL}/${completed?.id}/edit`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);

  const completedState = await visibleState(page);
  result.campaignPages.completed = { excerpt: completedState.text.slice(0, 400), primaryButtons: completedState.primaryButtons };

  record('completed_read_only_for_sending', ! completedState.text.includes('Review & send') && ! completedState.text.includes('Ready to send'), completedState.excerpt);
  record('completed_no_send_primary', ! completedState.primaryButtons.some((label) => /Review & send|Send/.test(label)), JSON.stringify(completedState.primaryButtons));

  const completedShot = await screenshot(page, RUN_DIR, '04-completed-builder.png');
  result.screenshots.push(completedShot);

  step('preview action');
  await page.goto(c4Url, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);
  await page.getByRole('button', { name: 'Preview' }).first().click().catch(() => {});
  await page.waitForTimeout(1500);
  const previewText = (await page.locator('body').innerText()).replace(/\s+/g, ' ');
  record('preview_is_customer_facing', previewText.includes('Leave a review') && ! /writereview\?placeid/.test(previewText), previewText.slice(0, 200));

  const previewShot = await screenshot(page, RUN_DIR, '05-builder-preview.png');
  result.screenshots.push(previewShot);
  await page.keyboard.press('Escape').catch(() => {});
  await page.waitForTimeout(800);

  step('tablet + mobile');
  const tablet = await browser.newContext({ viewport: { width: 834, height: 1112 } });
  await tablet.addCookies(cookies);
  const tabletPage = await tablet.newPage();
  await tabletPage.goto(c4Url, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(tabletPage);
  const tabletShot = await screenshotFull(tabletPage, RUN_DIR, '06-builder-tablet.png');
  result.screenshots.push(tabletShot);
  const tabletState = await visibleState(tabletPage);
  record('tablet_no_overflow', ! tabletState.horizontalOverflow);
  record('tablet_primary_action_visible', tabletState.text.includes(c4?.primary ?? 'Review & send'));

  const mobile = await browser.newContext({ viewport: { width: 390, height: 844 } });
  await mobile.addCookies(cookies);
  const mobilePage = await mobile.newPage();
  await mobilePage.goto(c4Url, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(mobilePage);
  const mobileShot = await screenshotFull(mobilePage, RUN_DIR, '07-builder-mobile.png');
  result.screenshots.push(mobileShot);
  const mobileState = await visibleState(mobilePage);
  record('mobile_no_overflow', ! mobileState.horizontalOverflow);
  record('mobile_no_technical_terms', ! TECHNICAL_TERMS.some((term) => mobileState.text.includes(term)), mobileState.text.slice(0, 200));

  const mobileCreate = await browser.newContext({ viewport: { width: 390, height: 844 } });
  await mobileCreate.addCookies(cookies);
  const mobileCreatePage = await mobileCreate.newPage();
  await mobileCreatePage.goto(CREATE_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(mobileCreatePage);
  const mobileCreateShot = await screenshotFull(mobileCreatePage, RUN_DIR, '08-new-campaign-mobile.png');
  result.screenshots.push(mobileCreateShot);
  const mobileCreateState = await visibleState(mobileCreatePage);
  record('mobile_create_no_overflow', ! mobileCreateState.horizontalOverflow);
  record('mobile_create_single_primary', mobileCreateState.primaryButtons.length === 1, JSON.stringify(mobileCreateState.primaryButtons));

  result.providerRequests = capture.providerRequests;
  result.consoleErrors = capture.consoleErrors;
  result.networkIssues = capture.networkIssues;
  record('no_provider_calls_on_render', capture.providerRequests.length === 0, capture.providerRequests.join(' | '));
  record('no_console_errors', capture.consoleErrors.length === 0, capture.consoleErrors.join(' | '));
  record('no_server_errors', capture.networkIssues.length === 0, capture.networkIssues.join(' | '));

  await browser.close();

  step('verifying nothing was sent');
  const after = tinkerJson(`
$user = App\\Models\\User::query()->where('email', 'tomtoe6600@gmail.com')->first();
auth()->login($user);
Filament\\Facades\\Filament::setCurrentPanel(Filament\\Facades\\Filament::getPanel('dashboard'));
$tenant = App\\Models\\Tenant::find(2);
Filament\\Facades\\Filament::setTenant($tenant);
$campaigns = App\\Models\\ReviewRequestCampaign::query()->where('tenant_id', $tenant->id)->get();
echo 'QA_JSON:'.json_encode([
    'sent_counts' => $campaigns->mapWithKeys(fn ($c) => [$c->name => (int) $c->sent_count])->all(),
    'statuses' => $campaigns->mapWithKeys(fn ($c) => [$c->name => (string) $c->status])->all(),
    'sent_status_rows' => App\\Models\\ReviewRequestCampaignRecipient::query()
        ->where('tenant_id', $tenant->id)
        ->where('status', App\\Constants\\ReviewRequestRecipientStatus::SENT)
        ->count(),
    'campaign_count' => $campaigns->count(),
]);
`);

  const normalize = (values) => Object.fromEntries(Object.entries(values ?? {}).sort(([a], [b]) => a.localeCompare(b)));
  const beforeCounts = Object.fromEntries(Object.entries(result.db?.campaigns ?? {}).map(([name, row]) => [name, row.sent_count]));
  const beforeStatuses = Object.fromEntries(Object.entries(result.db?.campaigns ?? {}).map(([name, row]) => [name, row.status]));

  const untouched = JSON.stringify(normalize(beforeCounts)) === JSON.stringify(normalize(after?.sent_counts))
    && JSON.stringify(normalize(beforeStatuses)) === JSON.stringify(normalize(after?.statuses))
    && (result.db?.sent_status_rows ?? -1) === (after?.sent_status_rows ?? -2)
    && (Object.keys(result.db?.campaigns ?? {}).length) === (after?.campaign_count ?? -1);

  result.realReviewRequestSends = 0;
  result.realSmsSends = 0;
  record('no_real_sends', untouched, `before=${JSON.stringify(beforeCounts)} after=${JSON.stringify(after?.sent_counts)}`);
  record('no_new_campaigns_created', (after?.campaign_count ?? -1) === Object.keys(result.db?.campaigns ?? {}).length);

  result.failedChecks = failedChecks;
  result.passed = failedChecks.length === 0;
  result.checksPassed = Object.values(checks).filter(Boolean).length;
  result.checksTotal = Object.keys(checks).length;

  console.log(JSON.stringify(result));

  if (failedChecks.length > 0) {
    process.exitCode = 1;
  }
}

main().catch((error) => {
  result.error = String(error && error.stack ? error.stack : error).slice(0, 800);
  result.passed = false;
  console.log(JSON.stringify(result));
  process.exitCode = 1;
});
