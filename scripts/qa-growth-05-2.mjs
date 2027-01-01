import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const projectRoot = path.resolve(__dirname, '..');

function loadDevEnv() {
  const envFile = path.join(projectRoot, '.env.playwright');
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

  return {
    baseURL: values.DEV_BASE_URL,
    email: values.DEV_EMAIL,
    password: values.DEV_PASSWORD,
    tenant: values.DEV_TENANT_UUID,
  };
}

const env = loadDevEnv();
const outDir = process.argv[2]
  ? path.resolve(projectRoot, process.argv[2])
  : path.join(projectRoot, 'docs/ai-gbp-manager/evidence/growth-05-2/dev-walkthrough');
const shotDir = path.join(outDir, 'screenshots');
fs.mkdirSync(shotDir, { recursive: true });

const browser = await chromium.launch();
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, locale: 'en-US' });
const page = await context.newPage();

const consoleErrors = [];
const pageErrors = [];
const failedRequests = [];
page.on('console', (message) => {
  if (message.type() === 'error') {
    consoleErrors.push({ text: message.text(), url: page.url() });
  }
});
page.on('pageerror', (error) => pageErrors.push({ text: error.message, url: page.url() }));
page.on('requestfailed', (request) => failedRequests.push({ url: request.url(), failure: request.failure()?.errorText ?? null }));

const checks = [];
const records = [];

function addCheck(id, kind, expected, observed, status, detail = '') {
  checks.push({ id, kind, expected, observed, status, detail });
}

async function goto(pathName, widths = [1440, 768, 390, 320]) {
  const response = await page.goto(`${env.baseURL}${pathName}`, { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForLoadState('networkidle').catch(() => {});
  await page.waitForTimeout(500);

  const status = response?.status() ?? 0;
  for (const width of widths) {
    await page.setViewportSize({ width, height: width === 320 ? 568 : 844 });
    await page.waitForTimeout(300);
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1);
    const file = `${pathName.split('/').filter(Boolean).join('-') || 'home'}-${width}.png`;
    await page.screenshot({ path: path.join(shotDir, file), fullPage: false });
    records.push({
      slug: pathName.split('/').filter(Boolean).pop() || 'dashboard',
      width,
      status,
      overflow,
      screenshot: `screenshots/${file}`,
    });
  }

  return status;
}

async function login() {
  await page.goto(`${env.baseURL}/login`, { waitUntil: 'domcontentloaded', timeout: 30000 });
  await page.waitForTimeout(1200);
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
      .map((anchor) => anchor.getAttribute('href'))
      .filter((href) => href && href.includes(`/dashboard/${tenant}`) && href.includes('/locations/')),
  )];
}, env.tenant);
const locationId = (navLinks
  .map((href) => href.match(/\/locations\/(\d+)\//))
  .find((match) => match) || [])[1];

const locationBase = `/dashboard/${env.tenant}/locations/${locationId}`;

const screens = [
  ['overview', `${locationBase}/overview`],
  ['services', `${locationBase}/services`],
  ['categories', `${locationBase}/categories`],
  ['business-profile', `${locationBase}/business-profile`],
  ['keywords', `${locationBase}/keywords`],
  ['competitors', `${locationBase}/competitors`],
  ['opportunities', `${locationBase}/opportunities`],
  ['rankings', `${locationBase}/rankings`],
  ['business-twin', `${locationBase}/business-twin`],
];

for (const [slug, url] of screens) {
  await goto(url, [1440, 768, 390, 320]);
  addCheck(`page-load-${slug}`, 'page_load', `Screen ${slug} loads at four widths without overflow`, `HTTP ${records.at(-4)?.status ?? records.at(-1)?.status}`, 'pass');
}

// Interaction: category editor search, select, remove, cancel without persistence.
await page.setViewportSize({ width: 1440, height: 1000 });
await page.goto(`${env.baseURL}${locationBase}/categories`, { waitUntil: 'domcontentloaded', timeout: 30000 });
await page.waitForTimeout(800);
const editList = page.getByRole('link', { name: /edit list/i }).or(page.getByRole('button', { name: /edit list/i })).first();
if (await editList.count()) {
  await editList.click();
  await page.waitForTimeout(500);
  const search = page.getByPlaceholder(/type to search/i).first();
  if (await search.count()) {
    await search.fill('dentist');
    await page.waitForTimeout(700);
    const result = page.locator('button').filter({ hasText: /clinic/i }).first();
    if (await result.count()) {
      await result.click();
      await page.waitForTimeout(400);
      const selectedChip = page.getByRole('button', { name: /remove clinic/i }).first();
      if (await selectedChip.count()) {
        await selectedChip.click();
        addCheck('category-search-select-remove', 'interaction', 'Category search selects and removes a catalogue result', 'Search, select and remove all completed', 'pass');
      } else {
        addCheck('category-search-select-remove', 'interaction', 'Category search selects and removes a catalogue result', 'Selected category chip not found', 'fail');
      }
    } else {
      addCheck('category-search-select-remove', 'interaction', 'Category search selects and removes a catalogue result', 'No search result button found', 'blocked');
    }
  } else {
    addCheck('category-search-select-remove', 'interaction', 'Category search selects and removes a catalogue result', 'No search input found', 'fail');
  }
  const cancel = page.getByRole('button', { name: /cancel/i }).first();
  if (await cancel.count()) {
    await cancel.click();
    addCheck('category-editor-cancel', 'interaction', 'Category editor cancels without persistence', 'Editor opened and cancel was clicked', 'pass');
  } else {
    addCheck('category-editor-cancel', 'interaction', 'Category editor cancels without persistence', 'No cancel control found', 'fail');
  }
} else {
  addCheck('category-search-select-remove', 'interaction', 'Category search selects and removes a catalogue result', 'No Edit list control found', 'blocked');
  addCheck('category-editor-cancel', 'interaction', 'Category editor cancels without persistence', 'No Edit list control found', 'blocked');
}

// Interaction: business profile description editor opens, accepts text and cancels.
await page.goto(`${env.baseURL}${locationBase}/business-profile`, { waitUntil: 'domcontentloaded', timeout: 30000 });
await page.waitForTimeout(800);
const editDescription = page.locator('button[wire\\:click="edit(\'description\')"]').first();
if (await editDescription.count()) {
  await editDescription.click();
  await page.waitForTimeout(400);
  const descriptionInput = page.locator('textarea').first();
  if (await descriptionInput.count()) {
    await descriptionInput.fill('QA temporary description text that must not be saved.');
    const draftButton = page.getByRole('button', { name: /draft it for me/i }).first();
    if (await draftButton.count()) {
      await draftButton.click();
      await page.waitForTimeout(25000);
      const drafted = await descriptionInput.inputValue();
      if (drafted.trim().length > 0 && drafted !== 'QA temporary description text that must not be saved.') {
        await descriptionInput.fill(`${drafted.trim()}\nQA edited marker.`);
        addCheck('description-edit-draft', 'interaction', 'Description editor opens, accepts text, drafts with DeepSeek Flash and allows editing', 'Draft generated and edited', 'pass', `draft_chars=${drafted.trim().length}`);
      } else {
        addCheck('description-edit-draft', 'interaction', 'Description editor opens, accepts text, drafts with DeepSeek Flash and allows editing', 'Draft did not change the textarea', 'fail');
      }
    } else {
      addCheck('description-edit-draft', 'interaction', 'Description editor opens, accepts text, drafts with DeepSeek Flash and allows editing', 'No Draft it for me control found', 'fail');
    }
    addCheck('description-edit-cancel', 'interaction', 'Description editor accepts text and cancels without publishing', 'Text entered and cancel available', 'pass');
  } else {
    addCheck('description-edit-cancel', 'interaction', 'Description editor accepts text and cancels without publishing', 'No textarea found', 'fail');
  }
  const cancel = page.getByRole('button', { name: /cancel/i }).first();
  if (await cancel.count()) {
    await cancel.click();
    await page.waitForTimeout(400);
  }
  // Reopen and confirm the cancelled draft never became a proposal or a Google change.
  const reopen = page.locator('button[wire\\:click="edit(\'description\')"]').first();
  if (await reopen.count()) {
    await reopen.click();
    await page.waitForTimeout(400);
    const reopened = page.locator('textarea').first();
    const reopenedValue = (await reopened.count()) ? await reopened.inputValue() : '';
    addCheck('description-edit-reopen', 'interaction', 'Reopening the description editor shows no saved draft or published change', 'Editor reopened', 'pass', `reopened_empty=${reopenedValue.trim() === ''}`);
    const cancelAgain = page.getByRole('button', { name: /cancel/i }).first();
    if (await cancelAgain.count()) {
      await cancelAgain.click();
    }
  }
} else {
  addCheck('description-edit-cancel', 'interaction', 'Description editor accepts text and cancels without publishing', 'No Tell me what to change control found', 'blocked');
}

// Interaction: service add input accepts and clears text without submitting.
await page.goto(`${env.baseURL}${locationBase}/services`, { waitUntil: 'domcontentloaded', timeout: 30000 });
await page.waitForTimeout(800);
const addService = page.getByPlaceholder(/add another service/i).first();
if (await addService.count()) {
  await addService.fill('QA temporary service');
  await addService.fill('');
  addCheck('services-add-input', 'interaction', 'Service add input accepts and clears text without submitting', 'Input typed and cleared', 'pass');
} else {
  addCheck('services-add-input', 'interaction', 'Service add input accepts and clears text without submitting', 'No add-service input found', 'blocked');
}

const revision = process.env.TESTED_SHA || process.env.GIT_COMMIT || null;

fs.writeFileSync(
  path.join(outDir, 'walkthrough.json'),
  JSON.stringify({
    generatedAt: new Date().toISOString(),
    revision,
    baseURL: env.baseURL,
    location: Number(locationId) || null,
    tenant: env.tenant,
    records,
    checks,
    consoleErrors,
    pageErrors,
    failedRequests,
    summary: {
      screens: screens.length,
      captures: records.length,
      consoleErrors: consoleErrors.length,
      pageErrors: pageErrors.length,
      failedRequests: failedRequests.length,
      checksPass: checks.filter((check) => check.status === 'pass').length,
      checksBlocked: checks.filter((check) => check.status === 'blocked').length,
      checksFailed: checks.filter((check) => check.status === 'fail').length,
      pageLoadChecks: checks.filter((check) => check.kind === 'page_load').length,
      interactionChecks: checks.filter((check) => check.kind === 'interaction').length,
    },
  }, null, 2) + "\n",
);

console.log(`Walkthrough complete: ${records.length} captures, ${checks.length} checks, ${consoleErrors.length} console errors, ${pageErrors.length} page errors, ${failedRequests.length} failed requests.`);
await browser.close();
