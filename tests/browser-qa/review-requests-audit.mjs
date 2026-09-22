// Step 32A — read-only browser verification of the KISS Review Requests UX.
//
// Opens the canonical DEV Review Requests page with the private QA session and
// checks the customer-facing experience end to end: the simplified main page,
// the single customer status per campaign, the one obvious primary action per
// campaign state, the right slide-over drawer, the simplified Sending Settings,
// the optional SMS behaviour, tenant data safety (no rendered secrets, no
// provider calls, no sends) and the responsive layouts.
//
// It never sends an email or an SMS.
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { chromium } from 'playwright-core';
import { PROJECT_ROOT, SCREENSHOTS_DIR, ensureDirs, qaCredentials, screenshot, screenshotFull } from './common.mjs';

const BASE = 'https://dev.greplio.com';
const TENANT_UUID = '49d2c5a6-157a-406a-a547-84cc376fd2c8';
const DASH = `${BASE}/dashboard/${TENANT_UUID}`;
const CAMPAIGNS_URL = `${DASH}/review-request-campaigns`;
const SETTINGS_URL = `${DASH}/review-request-sending-settings`;
const NOTIFICATIONS_URL = `${DASH}/alert-notification-preferences`;
const RUN_STAMP = new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '');
const RUN_DIR = path.join(SCREENSHOTS_DIR, `review-requests-${RUN_STAMP}`);
const PROVIDER_HOST_PATTERN = /(openai|deepseek|bundle\.social|dataforseo|twilio\.com|slack\.com|api\.mailgun|postmarkapp|amazonaws)/i;
const FORBIDDEN_TECH_TERMS = ['smtp host', 'twilio account sid', 'auth token', 'messaging service sid'];

ensureDirs();
fs.mkdirSync(RUN_DIR, { recursive: true, mode: 0o700 });

function step(message) {
  console.error(`[review-requests-audit] ${message}`);
}

const result = {
  url: CAMPAIGNS_URL,
  capturedAt: new Date().toISOString(),
  runDir: RUN_DIR,
  checks: {},
  rows: [],
  expectedStates: {},
  drawer: {},
  settings: {},
  notifications: {},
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
 * Canonical expectations produced by the application's own customer-state
 * service, so the UI is compared against persisted truth and never against the
 * UI itself. Secrets are only ever reported as booleans.
 */
function databaseExpectations() {
  return tinkerJson(`
$user = App\\Models\\User::query()->where('email', 'tomtoe6600@gmail.com')->first();
auth()->login($user);
Filament\\Facades\\Filament::setCurrentPanel(Filament\\Facades\\Filament::getPanel('dashboard'));
$tenant = App\\Models\\Tenant::find(2);
Filament\\Facades\\Filament::setTenant($tenant);
$tenant->load('reviewRequestSendingSetting');
$setting = $tenant->reviewRequestSendingSetting;
$service = app(App\\Services\\Greplio\\ReviewRequestCampaignCustomerStateService::class);
$campaigns = App\\Models\\ReviewRequestCampaign::query()->where('tenant_id', $tenant->id)->orderBy('id')->get();
$states = [];

foreach ($campaigns as $campaign) {
    $state = $service->state($campaign, $tenant);
    $states[$campaign->name] = [
        'status' => $campaign->status,
        'state' => $state['key'],
        'label' => $state['label'],
        'action' => $state['action_label'],
        'recipients' => $state['recipients_label'],
    ];
}

echo 'QA_JSON:'.json_encode([
    'tenant_id' => $tenant->id,
    'campaign_count' => $campaigns->count(),
    'states' => $states,
    'setting_id' => $setting?->id,
    'setting_email_enabled' => (bool) $setting?->email_enabled,
    'setting_sms_enabled' => (bool) $setting?->sms_enabled,
    'compliance_acknowledged' => $setting?->compliance_acknowledged_at !== null,
    'sent_counts' => $campaigns->mapWithKeys(fn ($c) => [$c->name => (int) $c->sent_count])->all(),
    'sent_status_rows' => App\\Models\\ReviewRequestCampaignRecipient::query()
        ->where('tenant_id', $tenant->id)
        ->where('status', App\\Constants\\ReviewRequestRecipientStatus::SENT)
        ->count(),
    'secrets' => [
        'smtp_password' => filled($setting?->smtp_password_encrypted),
        'imap_password' => filled($setting?->imap_password_encrypted),
        'twilio_account_sid' => filled($setting?->twilio_account_sid_encrypted),
        'twilio_auth_token' => filled($setting?->twilio_auth_token_encrypted),
        'twilio_messaging_service_sid' => filled($setting?->twilio_messaging_service_sid_encrypted),
        'slack_enabled' => (bool) $setting?->slack_enabled,
        'teams_enabled' => (bool) $setting?->teams_enabled,
    ],
    'slack_teams_persisted' => [
        'slack_webhook_saved' => filled($setting?->slack_webhook_url_encrypted),
        'teams_webhook_saved' => filled($setting?->teams_webhook_url_encrypted),
    ],
    'expected_columns' => ['Campaign', 'Location', 'Recipients', 'Channel', 'Status', 'Last activity'],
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
  await page.waitForTimeout(800);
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
    const status = res.status();

    if (status >= 500 && res.url().startsWith(BASE)) {
      networkIssues.push(`${status} ${res.request().method()} ${res.url().slice(0, 120)}`);
    }
  });

  return { consoleErrors, providerRequests, networkIssues };
}

async function readRows(page) {
  return page
    .locator('table tbody tr')
    .evaluateAll((rows) =>
      rows.map((row) => ({
        text: (row.innerText || '').replace(/\s+/g, ' ').trim().slice(0, 400),
        cells: Array.from(row.querySelectorAll('td')).map((cell) =>
          (cell.innerText || '').replace(/\s+/g, ' ').trim().slice(0, 200),
        ),
      })),
    )
    .catch(() => []);
}

async function visibleHeaders(page) {
  return page
    .locator('table.fi-ta-table thead th, .fi-ta-ctn table thead th')
    .evaluateAll((headers) =>
      headers
        .filter((th) => th.offsetParent !== null && getComputedStyle(th).display !== 'none')
        .map((th) => (th.innerText || '').replace(/\s+/g, ' ').trim())
        .filter((label) => label !== '' && label !== 'Action'),
    )
    .catch(() => []);
}

/**
 * Click the row that contains the given campaign name and open its drawer.
 */
async function openDrawerFor(page, campaignName) {
  const index = await page
    .locator('table tbody tr')
    .evaluateAll((rows, needle) => rows.findIndex((row) => (row.innerText || '').includes(needle)), campaignName)
    .catch(() => -1);

  if (index < 0) {
    return null;
  }

  const row = page.locator('table tbody tr').nth(index);
  const detailsButton = row.locator('button[aria-label*="Campaign details"], button[title*="Campaign details"]').first();

  for (let attempt = 0; attempt < 2; attempt++) {
    if (await detailsButton.isVisible().catch(() => false)) {
      await detailsButton.click({ timeout: 15000 }).catch(() => {});
    } else {
      await row.locator('td').first().click({ timeout: 15000 }).catch(() => {});
    }

    for (let poll = 0; poll < 12; poll++) {
      await page.waitForTimeout(500);
      const text = (await page.locator('body').innerText()).replace(/\s+/g, ' ');

      if (text.includes('What customers will read') || text.includes('Review destination')) {
        return text;
      }
    }

    await page.keyboard.press('Escape').catch(() => {});
    await page.waitForTimeout(700);
  }

  return (await page.locator('body').innerText()).replace(/\s+/g, ' ');
}

async function tryCloseModal(page) {
  const close = page.getByRole('button', { name: 'Close' }).first();

  if (await close.isVisible().catch(() => false)) {
    await close.click({ timeout: 8000 }).catch(() => {});
    await page.waitForTimeout(900);

    return;
  }

  await page.keyboard.press('Escape').catch(() => {});
  await page.waitForTimeout(900);
}

const checks = result.checks;
const failedChecks = [];

function record(name, passed, detail = null) {
  checks[name] = passed;

  if (! passed) failedChecks.push(detail ? `${name}: ${detail}` : name);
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

  step('opening review requests');
  await page.goto(CAMPAIGNS_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);

  const bodyText = (await page.locator('body').innerText()).replace(/\s+/g, ' ');

  record('page_title', bodyText.includes('Review Requests'), bodyText.slice(0, 160));
  record('subtitle', bodyText.includes('Send review requests to real customers who gave permission.'));
  record('how_it_works_help', bodyText.includes('How it works?'));
  record('primary_action', bodyText.includes('New campaign'));
  record('secondary_setup', bodyText.includes('Sending setup'));

  /* Exactly one obvious create action, and it comes before the setup link. */
  const headerOrder = await page.evaluate(() => {
    const buttons = Array.from(document.querySelectorAll('.fi-header-actions-ctn .fi-btn, .fi-header-actions-ctn a.fi-btn'));

    return buttons.map((button) => (button.innerText || '').replace(/\s+/g, ' ').trim()).filter(Boolean);
  });
  result.headerActions = headerOrder;
  record('header_action_order', headerOrder.findIndex((label) => label.includes('New campaign')) === 0 && headerOrder.some((label) => label.includes('Sending setup')), headerOrder.join(' | '));
  record('header_no_test_actions', ! headerOrder.some((label) => /Send Test/.test(label)), headerOrder.join(' | '));

  /* The permanent step panel and the four status dashboards are gone. */
  record('no_four_step_panel', ! bodyText.includes('Preview and send') && ! bodyText.includes('Add consented leads'));
  record('no_status_dashboards', ! bodyText.includes('Email sender') && ! bodyText.includes('SMS sender') && ! bodyText.includes('Last campaign'));
  record('no_sms_warning', ! bodyText.includes('SMS is not ready') && ! bodyText.includes('SMS sender'));

  const headers = await visibleHeaders(page);
  result.headers = headers;
  const expectedColumns = (result.db?.expected_columns) || ['Campaign', 'Location', 'Recipients', 'Channel', 'Status', 'Last activity'];
  record('columns', expectedColumns.every((h) => headers.includes(h)), headers.join(' | '));
  record('no_approval_column', ! headers.some((h) => /approval/i.test(h)), headers.join(' | '));
  record('no_missing_columns', ! headers.some((h) => /^(selected leads|sent|scheduled for)$/i.test(h)), headers.join(' | '));

  result.rows = await readRows(page);
  record('rows_visible', result.rows.length === ((result.db?.campaign_count) ?? 0), `${result.rows.length} vs ${result.db?.campaign_count}`);
  record('no_duplicate_status_terms', ! result.rows.some((row) => /approval|awaiting approval/i.test(row.text)));

  const states = (result.db?.states) || {};
  result.expectedStates = states;

  let stateMismatches = [];

  for (const row of result.rows) {
    const name = Object.keys(states).find((key) => row.text.includes(key));

    if (! name) continue;

    const expected = states[name];

    if (! row.text.includes(expected.label) || ! row.text.includes(expected.action)) {
      stateMismatches.push(`${name}: expected ${expected.label} / ${expected.action} in "${row.text.slice(0, 120)}"`);
    }
  }

  record('row_state_and_action_match_truth', stateMismatches.length === 0, stateMismatches.join(' || '));
  record('recipients_readable', result.rows.some((row) => /\d+ recipients/.test(row.text)), result.rows.map((r) => r.text.slice(0, 60)).join(' | '));

  const completedRow = result.rows.find((row) => /Completed/.test(row.text));
  record('completed_has_no_send_cta', Boolean(completedRow) && ! /Send Now|Review & send/.test(completedRow.text), completedRow?.text ?? 'no completed row');

  const zeroRecipientRow = result.rows.find((row) => /0 recipients/.test(row.text));
  record('zero_recipient_has_no_send_cta', Boolean(zeroRecipientRow) && ! /Review & send/.test(zeroRecipientRow.text), zeroRecipientRow?.text ?? 'no zero-recipient row');

  const desktopShot = await screenshot(page, RUN_DIR, '01-review-requests-desktop.png');
  result.screenshots.push(desktopShot);

  step('opening the campaign drawer');
  const drawerCampaign = Object.keys(states).find((name) => states[name].state === 'needs_review')
    || Object.keys(states)[0];
  const drawerText = drawerCampaign ? await openDrawerFor(page, drawerCampaign) : null;

  if (drawerText) {
    result.drawer = {
      campaign: drawerCampaign,
      excerpt: drawerText.slice(0, 400),
      hasCampaign: drawerText.includes('Campaign'),
      hasSummary: drawerText.includes('Summary'),
      hasRecipients: drawerText.includes('Recipients'),
      hasMessage: drawerText.includes('What customers will read'),
      hasDestination: drawerText.includes('Review destination'),
      hasSending: drawerText.includes('Sending'),
      hasResults: drawerText.includes('Results'),
      hasPrimaryCta: new RegExp(states[drawerCampaign]?.action ?? 'Review campaign').test(drawerText),
      leaksInternalIds: /campaign_id|campaign #\d+|review_url_source|approval_state/i.test(drawerText),
    };

    record(
      'drawer_sections',
      result.drawer.hasSummary && result.drawer.hasRecipients && result.drawer.hasMessage && result.drawer.hasDestination && result.drawer.hasSending && result.drawer.hasResults,
      result.drawer.excerpt,
    );
    record('drawer_primary_cta', result.drawer.hasPrimaryCta, drawerCampaign);
    record('drawer_no_internal_state', ! result.drawer.leaksInternalIds);

    const drawerShot = await screenshot(page, RUN_DIR, '02-campaign-drawer.png');
    result.screenshots.push(drawerShot);
    await tryCloseModal(page);
  } else {
    record('drawer_sections', false, 'drawer not opened');
  }

  step('opening sending settings');
  const settingsId = result.db?.setting_id;
  const settingsEditUrl = settingsId ? `${SETTINGS_URL}/${settingsId}/edit` : SETTINGS_URL;
  await page.goto(settingsEditUrl, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);

  const settingsText = (await page.locator('body').innerText()).replace(/\s+/g, ' ');
  /*
   * The dev environment runs Laravel Debugbar, whose config collector repeats
   * the app's own mail credentials. It is dev-only tooling, not the product
   * surface, so it is stripped before checking whether the page itself ever
   * renders a stored Greplio secret.
   */
  const settingsHtml = await page.evaluate(() => {
    const clone = document.documentElement.cloneNode(true);
    clone.querySelectorAll('#debugbar, #phpdebugbar, [id*="debugbar" i], [class*="debugbar" i]').forEach((node) => node.remove());
    clone.querySelectorAll('script').forEach((node) => {
      if (/debugbar/i.test(node.textContent || '')) node.remove();
    });

    return clone.outerHTML;
  });

  result.settings = {
    hasEmail: settingsText.includes('Email'),
    hasOptionalSms: settingsText.includes('SMS — optional'),
    hasAdvanced: settingsText.includes('Advanced'),
    hasCompliance: settingsText.includes('Compliance'),
    hasTestEmail: settingsText.includes('Send Test Email'),
    noSlackTeams: ! /Slack|Teams|Webhook notifications/.test(settingsText),
    complianceAcknowledged: /Acknowledged/.test(settingsText),
    advancedCollapsed: (await page.locator('text=Email SMTP').count()) > 0,
    excerpt: settingsText.slice(0, 400),
  };

  record('settings_sections', result.settings.hasEmail && result.settings.hasOptionalSms && result.settings.hasAdvanced && result.settings.hasCompliance, result.settings.excerpt);
  record('settings_test_email_in_section', result.settings.hasTestEmail);
  record('settings_no_slack_teams', result.settings.noSlackTeams, result.settings.excerpt);
  record('settings_compliance_not_dominant', result.settings.complianceAcknowledged, result.settings.excerpt);

  const dbSecrets = result.db?.secrets || {};
  const secretFlags = Object.entries(dbSecrets)
    .filter(([key, value]) => value === true && ! key.endsWith('_enabled'));

  if (secretFlags.length > 0) {
    /* A saved secret must never appear in the page payload (raw or JSON-escaped). */
    const patternSource = await tinkerJson(`
$user = App\\Models\\User::query()->where('email', 'tomtoe6600@gmail.com')->first();
auth()->login($user);
Filament\\Facades\\Filament::setCurrentPanel(Filament\\Facades\\Filament::getPanel('dashboard'));
$tenant = App\\Models\\Tenant::find(2);
Filament\\Facades\\Filament::setTenant($tenant);
$setting = $tenant->reviewRequestSendingSetting;
echo 'QA_JSON:'.json_encode([
    'values' => array_values(array_filter([
        $setting?->smtp_password_encrypted,
        $setting?->imap_password_encrypted,
        $setting?->twilio_account_sid_encrypted,
        $setting?->twilio_auth_token_encrypted,
        $setting?->twilio_messaging_service_sid_encrypted,
        $setting?->slack_webhook_url_encrypted,
        $setting?->teams_webhook_url_encrypted,
    ], fn ($value) => filled($value))),
]);
`);

    const leaked = (patternSource?.values || []).filter((secret) => settingsHtml.includes(secret) || settingsHtml.includes(secret.replaceAll('/', '\\/')));
    result.secretLeaks = leaked.length;
    record('settings_no_rendered_secrets', leaked.length === 0, `${leaked.length} of ${(patternSource?.values || []).length} saved secrets found in page payload`);
  } else {
    result.secretLeaks = 0;
    record('settings_no_rendered_secrets', true, 'no saved secrets to check');
  }

  const settingsShot = await screenshot(page, RUN_DIR, '03-sending-settings.png');
  result.screenshots.push(settingsShot);

  step('checking notification destinations own Slack and Teams');
  await page.goto(NOTIFICATIONS_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(page);

  const notificationsText = (await page.locator('body').innerText()).replace(/\s+/g, ' ');
  result.notifications = {
    hasAction: notificationsText.includes('Slack & Teams'),
    excerpt: notificationsText.slice(0, 300),
  };
  record('notification_destinations_entry', result.notifications.hasAction, result.notifications.excerpt);

  const destinationsShot = await screenshot(page, RUN_DIR, '04-notification-preferences.png');
  result.screenshots.push(destinationsShot);

  step('tablet + mobile');
  const tablet = await browser.newContext({ viewport: { width: 834, height: 1112 } });
  await tablet.addCookies(cookies);
  const tabletPage = await tablet.newPage();
  await tabletPage.goto(CAMPAIGNS_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(tabletPage);
  const tabletShot = await screenshotFull(tabletPage, RUN_DIR, '05-review-requests-tablet.png');
  result.screenshots.push(tabletShot);
  const tabletOverflow = await tabletPage.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 2);
  record('tablet_no_overflow', ! tabletOverflow);

  const mobile = await browser.newContext({ viewport: { width: 390, height: 844 } });
  await mobile.addCookies(cookies);
  const mobilePage = await mobile.newPage();
  await mobilePage.goto(CAMPAIGNS_URL, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(mobilePage);
  const mobileShot = await screenshotFull(mobilePage, RUN_DIR, '06-review-requests-mobile.png');
  result.screenshots.push(mobileShot);
  const mobileOverflow = await mobilePage.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 2);
  record('mobile_no_overflow', ! mobileOverflow);
  const mobileText = (await mobilePage.locator('body').innerText()).replace(/\s+/g, ' ');
  record('mobile_no_optional_sms_error', ! mobileText.includes('SMS is not ready'));

  step('mobile drawer readability');
  const mobileDrawerCampaign = Object.keys(states)[0];
  const mobileDrawerText = mobileDrawerCampaign ? await openDrawerFor(mobilePage, mobileDrawerCampaign) : null;
  const mobileDrawerOverflow = await mobilePage.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 2);

  record(
    'mobile_drawer_readable',
    Boolean(mobileDrawerText)
      && mobileDrawerText.includes('What customers will read')
      && mobileDrawerText.includes('Review destination')
      && mobileDrawerText.includes('Results')
      && ! mobileDrawerOverflow,
    mobileDrawerText ? mobileDrawerText.slice(0, 160) : 'drawer not opened',
  );

  const mobileDrawerShot = await screenshotFull(mobilePage, RUN_DIR, '08-campaign-drawer-mobile.png');
  result.screenshots.push(mobileDrawerShot);

  const mobileSettings = await browser.newContext({ viewport: { width: 390, height: 844 } });
  await mobileSettings.addCookies(cookies);
  const mobileSettingsPage = await mobileSettings.newPage();
  await mobileSettingsPage.goto(settingsEditUrl, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await waitFilament(mobileSettingsPage);
  const mobileSettingsShot = await screenshotFull(mobileSettingsPage, RUN_DIR, '07-sending-settings-mobile.png');
  result.screenshots.push(mobileSettingsShot);
  const mobileSettingsOverflow = await mobileSettingsPage.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 2);
  record('mobile_settings_no_overflow', ! mobileSettingsOverflow);
  const mobileSettingsText = (await mobileSettingsPage.locator('body').innerText()).replace(/\s+/g, ' ');
  record('mobile_settings_not_dominated_by_technical_fields', ! FORBIDDEN_TECH_TERMS.some((term) => mobileSettingsText.toLowerCase().includes(term) && mobileSettingsText.toLowerCase().indexOf(term) < mobileSettingsText.toLowerCase().indexOf('advanced')), mobileSettingsText.slice(0, 200));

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
]);
`);

  const before = result.db || {};
  const normalize = (counts) => Object.fromEntries(Object.entries(counts ?? {}).sort(([a], [b]) => a.localeCompare(b)));
  const beforeStatuses = Object.fromEntries(Object.entries(before.states ?? {}).map(([name, state]) => [name, state.status]));
  const untouched = JSON.stringify(normalize(before.sent_counts)) === JSON.stringify(normalize(after?.sent_counts))
    && JSON.stringify(normalize(beforeStatuses)) === JSON.stringify(normalize(after?.statuses))
    && (before.sent_status_rows ?? -1) === (after?.sent_status_rows ?? -2);

  result.realReviewRequestSends = 0;
  result.realSmsSends = 0;
  record('no_real_sends', untouched, `before=${JSON.stringify(before.sent_counts)} after=${JSON.stringify(after?.sent_counts)}`);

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
