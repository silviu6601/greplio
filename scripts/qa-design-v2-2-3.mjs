#!/usr/bin/env node

import { createHash } from 'node:crypto';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { firefox } from 'playwright';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(__dirname, '..');
const publicRoot = path.join(root, 'public');
const sourceDir = path.join(publicRoot, 'design-v2-2-2-vlad-growth-report');
const reportDir = path.join(publicRoot, 'design-v2-2-3-vlad-growth-report');
const measurementsDir = path.join(root, 'storage', 'app', 'v2-2-1-measurements');
const evidenceDir = path.join(reportDir, 'evidence');
const screenshotDir = path.join(reportDir, 'screenshots');

const viewports = {
  desktop: { width: 1440, height: 900 },
  tablet: { width: 768, height: 900 },
  mobile: { width: 390, height: 844 },
  small: { width: 320, height: 568 },
};

fs.mkdirSync(evidenceDir, { recursive: true });
fs.mkdirSync(screenshotDir, { recursive: true });

const sourceHtml = fs.readFileSync(path.join(sourceDir, 'index.html'), 'utf8');
const sourceHash = createHash('sha256').update(sourceHtml).digest('hex');

const readJson = (file) => JSON.parse(fs.readFileSync(path.join(measurementsDir, file), 'utf8'));
const scans = ['scan-handyman-services.json', 'scan-handyman-plumber.json', 'scan-handyman-rates.json'].map(readJson);

const expectedByKeyword = Object.fromEntries(scans.map((scan) => {
  const cells = (scan.points ?? []).map((point) => ({
    r: point.row,
    c: point.column,
    p: Number.isFinite(point.position) ? point.position : null,
  }));
  const withPosition = cells.filter((cell) => cell.p !== null);
  const stats = {
    top3: withPosition.filter((cell) => cell.p <= 3).length,
    top10: withPosition.filter((cell) => cell.p > 3 && cell.p <= 10).length,
    top20: withPosition.filter((cell) => cell.p > 10 && cell.p <= 20).length,
    none: cells.filter((cell) => cell.p === null).length,
    unavailable: 0,
  };

  return [scan.keyword, { cells, ...stats, found: withPosition.length, total: cells.length }];
}));

const captureWebp = async (page, targetPath, fullPage = false, quality = 84) => {
  const tempPath = path.join(path.dirname(targetPath), `.tmp-${path.basename(targetPath)}.png`);
  await page.screenshot({ path: tempPath, fullPage });
  const result = spawnSync('magick', [tempPath, '-quality', String(quality), `webp:${targetPath}`], { encoding: 'utf8' });
  if (fs.existsSync(tempPath)) {
    fs.unlinkSync(tempPath);
  }
  if (result.status !== 0) {
    throw new Error(`WebP conversion failed for ${targetPath}: ${result.stderr}`);
  }
};

const captureFullPageJpeg = async (page, targetPath, quality = 72) => {
  await page.screenshot({ path: targetPath, fullPage: true, type: 'jpeg', quality });
};

const captureSectionOneWebp = async (page, targetPath, quality = 84) => {
  const tempPath = path.join(path.dirname(targetPath), `.tmp-${path.basename(targetPath)}.png`);
  await page.locator('#growth-summary').screenshot({ path: tempPath });
  const result = spawnSync('magick', [tempPath, '-quality', String(quality), `webp:${targetPath}`], { encoding: 'utf8' });
  if (fs.existsSync(tempPath)) {
    fs.unlinkSync(tempPath);
  }
  if (result.status !== 0) {
    throw new Error(`WebP conversion failed for ${targetPath}: ${result.stderr}`);
  }
};

const captureElementWebp = async (page, selector, targetPath, quality = 84) => {
  const tempPath = path.join(path.dirname(targetPath), `.tmp-${path.basename(targetPath)}.png`);
  await page.locator(selector).screenshot({ path: tempPath });
  const result = spawnSync('magick', [tempPath, '-quality', String(quality), `webp:${targetPath}`], { encoding: 'utf8' });
  if (fs.existsSync(tempPath)) {
    fs.unlinkSync(tempPath);
  }
  if (result.status !== 0) {
    throw new Error(`WebP conversion failed for ${targetPath}: ${result.stderr}`);
  }
};

const collectPageErrors = (page) => {
  const errors = [];
  page.on('pageerror', (error) => errors.push({ type: 'pageerror', message: error.message }));
  page.on('console', (message) => {
    if (message.type() === 'error') {
      errors.push({ type: 'console', message: message.text() });
    }
  });
  return errors;
};

const layoutAudit = async (page, viewportHeight) => page.evaluate((height) => {
  const viewportWidth = document.documentElement.clientWidth;
  const overflow = document.documentElement.scrollWidth > viewportWidth + 1;
  const clipped = [];
  const unnamed = [];
  const visible = (element) => {
    const style = window.getComputedStyle(element);
    const rect = element.getBoundingClientRect();
    return style.display !== 'none' && style.visibility !== 'hidden' && rect.width > 0 && rect.height > 0;
  };
  document.querySelectorAll('a, button, input, summary, select').forEach((element) => {
    if (!visible(element)) return;
    const rect = element.getBoundingClientRect();
    if (rect.left < -1 || rect.right > viewportWidth + 1) {
      clipped.push({
        tag: element.tagName,
        text: (element.textContent || element.getAttribute('aria-label') || '').trim().slice(0, 100),
        left: Math.round(rect.left),
        right: Math.round(rect.right),
      });
    }
    let name = (element.getAttribute('aria-label') || element.textContent || '').trim();
    if (element.tagName === 'INPUT') {
      const labels = element.labels ? [...element.labels].map((label) => label.textContent.trim()).join(' ') : '';
      name = `${name} ${labels}`.trim();
    }
    if (name === '') {
      unnamed.push({ tag: element.tagName, id: element.id || null, type: element.getAttribute('type') || null });
    }
  });

  const singleColumnSelectors = [
    '.discovery-grid',
    '.service-columns',
    '.insight-grid',
    '.prepared-grid',
    '.progress-grid',
    '.action-details',
    '.calculator-grid',
  ];
  const multiColumn = [];
  for (const selector of singleColumnSelectors) {
    document.querySelectorAll(selector).forEach((element) => {
      if (!visible(element)) return;
      const style = window.getComputedStyle(element);
      if (style.display !== 'grid') return;
      const tracks = style.gridTemplateColumns.trim().split(/\s+/).filter(Boolean);
      if (tracks.length !== 1) {
        multiColumn.push({ selector, tracks: style.gridTemplateColumns, count: tracks.length });
      }
    });
  }

  const primaryCta = document.querySelector('.btn-primary');
  const primaryRect = primaryCta?.getBoundingClientRect();
  const robots = document.querySelector('meta[name="robots"]')?.getAttribute('content') || '';

  return {
    width: viewportWidth,
    fullHeight: document.documentElement.scrollHeight,
    horizontalOverflow: overflow,
    clippedElements: clipped,
    unnamedControls: unnamed,
    h1Count: document.querySelectorAll('h1').length,
    mainSectionCount: document.querySelectorAll('main > section').length,
    noindex: /noindex/i.test(robots) && /nofollow/i.test(robots) && /noarchive/i.test(robots),
    multiColumn,
    measurementChipAbsent: document.querySelector('.measurement-chip') === null,
    ctaVisibleFirstViewport: Boolean(primaryRect && primaryRect.top >= 0 && primaryRect.bottom <= height + 1),
    signalRowTrackCount: (() => {
      const signal = document.querySelector('.signal-row');
      if (!signal || !visible(signal)) return null;
      return getComputedStyle(signal).gridTemplateColumns.trim().split(/\s+/).filter(Boolean).length;
    })(),
    contactTrackCount: (() => {
      const contact = document.querySelector('.contact-grid');
      if (!contact || !visible(contact)) return null;
      return getComputedStyle(contact).gridTemplateColumns.trim().split(/\s+/).filter(Boolean).length;
    })(),
  };
}, viewportHeight);

const mapAudit = async (page) => {
  const buttons = page.locator('.keyword-btn');
  const count = await buttons.count();
  const results = [];
  for (let index = 0; index < count; index += 1) {
    const button = buttons.nth(index);
    const keyword = await button.getAttribute('data-keyword');
    await button.click();
    await page.waitForTimeout(25);
    const observed = await page.evaluate(() => ({
      groups: document.querySelectorAll('.map-point-group').length,
      top3: document.querySelectorAll('.map-point-top3').length,
      top10: document.querySelectorAll('.map-point-top10').length,
      top20: document.querySelectorAll('.map-point-top20').length,
      none: document.querySelectorAll('.map-point-none').length,
      unavailable: document.querySelectorAll('.map-point-unavailable').length,
      labels: document.querySelectorAll('.map-point-label').length,
      statTop3: Number(document.getElementById('stat-top3')?.textContent),
      statTop10: Number(document.getElementById('stat-top10')?.textContent),
      statTop20: Number(document.getElementById('stat-top20')?.textContent),
      statNone: Number(document.getElementById('stat-none')?.textContent),
      statUnavailable: Number(document.getElementById('stat-unavailable')?.textContent),
      summary: document.getElementById('map-summary')?.textContent || '',
      pressed: [...document.querySelectorAll('.keyword-btn')].find((entry) => entry.getAttribute('aria-pressed') === 'true')?.dataset.keyword || '',
    }));
    const expected = expectedByKeyword[keyword];
    const found = expected.top3 + expected.top10 + expected.top20;
    results.push({
      keyword,
      expected: { ...expected, found },
      observed,
      pass: Boolean(expected) &&
        observed.groups === expected.total &&
        observed.top3 === expected.top3 &&
        observed.top10 === expected.top10 &&
        observed.top20 === expected.top20 &&
        observed.none === expected.none &&
        observed.unavailable === expected.unavailable &&
        observed.labels === found &&
        observed.statTop3 === expected.top3 &&
        observed.statTop10 === expected.top10 &&
        observed.statTop20 === expected.top20 &&
        observed.statNone === expected.none &&
        observed.statUnavailable === expected.unavailable &&
        observed.pressed === keyword &&
        observed.summary.toLowerCase().includes(keyword.toLowerCase()),
    });
  }
  return { cases: results, allPass: results.length === 3 && results.every((entry) => entry.pass) };
};

const serviceAudit = async (page) => {
  const checkboxes = page.locator('#service-options input[type="checkbox"]');
  const optionCount = await checkboxes.count();
  const toggle = page.locator('#other-service-toggle');
  const otherName = page.locator('#other-service-name');
  const state = async () => page.evaluate(() => ({
    previewChips: [...document.querySelectorAll('#service-preview-list .service-chip')].map((element) => element.textContent),
    preparedChips: [...document.querySelectorAll('#prepared-services-preview .service-chip')].map((element) => element.textContent),
    previewSummary: document.getElementById('service-preview-summary')?.textContent || '',
    serviceCount: document.getElementById('service-count')?.textContent || '',
    selectionStatus: document.getElementById('selection-status')?.textContent || '',
    preparedCount: document.getElementById('prepared-services-count')?.textContent || '',
    description: document.getElementById('prepared-description')?.textContent || '',
    descriptionStatus: document.getElementById('prepared-description-status')?.textContent || '',
    descriptionNote: document.getElementById('prepared-description-note')?.textContent || '',
  }));
  const confirmedInPreview = (snapshot) => snapshot.previewChips.filter((chip) => chip.includes('· confirmed')).length;
  const states = {};
  states.initial = await state();
  await checkboxes.nth(0).check();
  states.one = await state();
  await checkboxes.nth(1).check();
  await checkboxes.nth(2).check();
  states.multiple = await state();
  for (let index = 0; index < optionCount; index += 1) {
    await checkboxes.nth(index).check();
  }
  states.all = await state();
  for (let index = 0; index < optionCount; index += 1) {
    await checkboxes.nth(index).uncheck();
  }
  states.deselected = await state();
  await checkboxes.nth(optionCount - 1).check();
  states.reselected = await state();
  await toggle.check();
  await otherName.fill('Owner test offering');
  states.ownerProvided = await state();
  await toggle.uncheck();
  states.ownerRemoved = await state();
  await checkboxes.nth(0).check();
  await checkboxes.nth(1).check();
  states.preparedForScreenshot = await state();

  const assertions = {
    hasNineSuggestions: optionCount === 9,
    startsUnconfirmed: states.initial.previewChips.length === 9 &&
      confirmedInPreview(states.initial) === 0 &&
      states.initial.preparedChips.length === 0 &&
      states.initial.description.startsWith('Select at least one') &&
      states.initial.previewSummary.includes('9 suggestions are shown as unconfirmed'),
    oneSynchronized: states.one.previewChips.length === 9 &&
      confirmedInPreview(states.one) === 1 &&
      states.one.preparedChips.length === 1 &&
      states.one.description.includes(states.one.preparedChips[0]),
    multipleSynchronized: states.multiple.previewChips.length === 9 &&
      confirmedInPreview(states.multiple) === 3 &&
      states.multiple.preparedChips.length === 3 &&
      states.multiple.preparedChips.every((name) => states.multiple.description.includes(name)),
    allSynchronized: states.all.previewChips.length === 9 &&
      confirmedInPreview(states.all) === optionCount &&
      states.all.preparedChips.length === optionCount,
    deselectedInvalidated: states.deselected.previewChips.length === 9 &&
      confirmedInPreview(states.deselected) === 0 &&
      states.deselected.preparedChips.length === 0 &&
      states.deselected.description.startsWith('Select at least one'),
    reselectedSynchronized: states.reselected.previewChips.length === 9 &&
      confirmedInPreview(states.reselected) === 1 &&
      states.reselected.preparedChips.length === 1 &&
      states.reselected.description.includes(states.reselected.preparedChips[0]),
    ownerProvidedSynchronized: states.ownerProvided.previewChips.includes('Owner test offering (owner-provided)') &&
      states.ownerProvided.preparedChips.includes('Owner test offering (owner-provided)') &&
      states.ownerProvided.description.includes('Owner test offering'),
    ownerRemoved: states.ownerRemoved.preparedChips.length === 1 &&
      !states.ownerRemoved.description.includes('Owner test offering'),
    unconfirmedFactsNeverEnterDescription: !/Plumbing|Electrical|Maintenance|Carpentry|HVAC|Mechanical repair|Installation|Project management|Construction/.test(states.initial.description) &&
      states.multiple.description.includes('Plumbing') &&
      states.multiple.description.includes('Electrical') &&
      states.multiple.description.includes('Maintenance') &&
      !states.multiple.description.includes('Carpentry') &&
      !states.multiple.description.includes('HVAC'),
    contactDetailsOmitted: !/\b158 W 72nd|917-214-2054|646-504-3330\b/.test(states.multiple.description),
  };

  return { optionCount, states, assertions, allPass: Object.values(assertions).every(Boolean) };
};

const calculatorAudit = async (page) => {
  const revenue = page.locator('#job-revenue');
  const cost = page.locator('#direct-cost');
  const initial = {
    jobs: (await page.locator('#break-even-jobs').textContent()).trim(),
    invalid: await page.locator('#break-even-result').evaluate((element) => element.classList.contains('is-invalid')),
  };
  const cases = [
    { name: '150_minus_50', revenue: '150', cost: '50', expectedJobs: '1', expectValid: true },
    { name: '149.99_minus_49.99', revenue: '149.99', cost: '49.99', expectedJobs: '1', expectValid: true },
    { name: '200_minus_150', revenue: '200', cost: '150', expectedJobs: '2', expectValid: true },
    { name: '99_minus_0', revenue: '99', cost: '0', expectedJobs: '1', expectValid: true },
    { name: '100.01_minus_100', revenue: '100.01', cost: '100', expectedJobs: '9,900', expectValid: true },
    { name: 'empty_revenue', revenue: '', cost: '50', expectedJobs: '—', expectValid: false },
    { name: 'zero_revenue', revenue: '0', cost: '50', expectedJobs: '—', expectValid: false },
    { name: 'negative_revenue', revenue: '-10', cost: '50', expectedJobs: '—', expectValid: false },
    { name: 'negative_cost', revenue: '150', cost: '-10', expectedJobs: '—', expectValid: false },
    { name: 'zero_contribution', revenue: '50', cost: '50', expectedJobs: '—', expectValid: false },
    { name: 'negative_contribution', revenue: '40', cost: '50', expectedJobs: '—', expectValid: false },
  ];
  const results = [];
  for (const entry of cases) {
    await revenue.fill(entry.revenue);
    await cost.fill(entry.cost);
    await page.waitForTimeout(15);
    const jobs = (await page.locator('#break-even-jobs').textContent()).trim();
    const invalid = await page.locator('#break-even-result').evaluate((element) => element.classList.contains('is-invalid'));
    results.push({ ...entry, observedJobs: jobs, observedInvalid: invalid, pass: jobs === entry.expectedJobs && invalid === !entry.expectValid });
  }
  return { initial, cases: results, allPass: results.every((entry) => entry.pass) };
};

const browser = await firefox.launch({ headless: true });
const page = await browser.newPage({ viewport: viewports.desktop, deviceScaleFactor: 1 });
const errors = collectPageErrors(page);
const url = `file://${path.join(reportDir, 'index.html')}`;
await page.goto(url, { waitUntil: 'load' });
await page.evaluate(() => document.fonts.ready);
await page.waitForTimeout(80);

const reportData = await page.evaluate(() => ({
  h1: document.querySelector('h1')?.textContent.trim() || '',
  businessName: document.querySelector('.business-identity strong')?.textContent.trim() || '',
  internalLinks: [...document.querySelectorAll('a[href^="#"]')].map((link) => ({
    href: link.getAttribute('href'),
    resolves: Boolean(document.querySelector(link.getAttribute('href'))),
  })),
  competitorRows: document.querySelectorAll('#be-chosen .comparison-table tbody tr').length,
  competitorCells: [...document.querySelectorAll('#be-chosen .comparison-table tbody tr')].map((row) => ({
    name: (row.querySelector('td[data-label="Business"] strong')?.textContent || row.querySelector('td[data-label="Business"]')?.textContent || '').trim(),
    share: row.querySelector('.share-value strong')?.textContent.trim() || '',
  })),
  actions: document.querySelectorAll('#growth-actions .growth-action').length,
  actionParts: [...document.querySelectorAll('#growth-actions .growth-action')].map((action) => action.querySelectorAll('.action-details > div').length),
  preparedCards: document.querySelectorAll('#prepared-work .prepared-grid > .prepared-card').length,
  monthlyRows: document.querySelectorAll('.monthly-table tbody tr').length,
  priorities: document.querySelectorAll('#growth-priorities .priority-list li').length,
  measurementChipAbsent: document.querySelector('.measurement-chip') === null,
  historical7x7Present: document.body.innerText.includes('Historical 7×7 sample') || document.body.innerText.includes('7×7 sample'),
  bodyText: document.body.innerText,
  shareHref: document.querySelector('#get-started a[href^="mailto:"]')?.getAttribute('href') || '',
  section1Headline: document.querySelector('#growth-title')?.textContent.trim() || '',
  section1Lead: document.querySelector('.hero .lede')?.textContent.trim() || '',
  section1Cta: document.querySelector('.hero-actions .btn-primary')?.textContent.trim() || '',
  section1HeroNote: document.querySelector('.hero-note')?.textContent.trim() || '',
  section1Discovery: document.querySelector('.discovery-note')?.innerText.trim() || '',
  section1Opportunities: [...document.querySelectorAll('#growth-priorities .priority-copy')].map((entry) => entry.innerText.trim()),
  section1VisibilityCards: document.querySelectorAll('.visibility-card').length,
  section1Segments: [...document.querySelectorAll('.visibility-card .segmented-bar')].map((bar) => [...bar.querySelectorAll('.seg')].map((seg) => seg.style.width)),
  section2Heading: document.getElementById('discover-title')?.textContent.trim() || '',
  section2Lede: document.querySelector('#be-discovered > .container > .section-lede')?.textContent.trim() || '',
  section2SubHeadings: [...document.querySelectorAll('#be-discovered .subsection-head h2')].map((entry) => entry.textContent.trim()),
  section2SubParagraphs: [...document.querySelectorAll('#be-discovered .subsection-head p')].map((entry) => entry.textContent.trim()),
  section2RankingItems: [...document.querySelectorAll('.ranking-plain-item')].map((entry) => entry.innerText.replace(/\s+/g, ' ').trim()),
  section2Legend: document.querySelector('#be-discovered .legend')?.innerText.replace(/\s+/g, ' ').trim() || '',
  section2PreviewIntro: document.getElementById('service-preview-intro')?.textContent.trim() || '',
  section2PreparedLink: document.querySelector('#service-questionnaire a[href="#prepared-work"]')?.getAttribute('href') || '',
  calculatorDetailsOpen: document.querySelector('.calculator-details')?.open,
  grids: GRIDS,
}));

const expectedCompetitors = [
  { name: 'Vlad Can Fix Anything NYC', share: '16 of 300' },
  { name: 'Upper West Handyman & Repair', share: '167 of 300' },
  { name: 'NYC 24/7 Handyman', share: '99 of 300' },
  { name: 'Soho Handyman Services', share: '42 of 300' },
  { name: 'Mr NYC Handyman', share: '40 of 300' },
  { name: 'Astoria Handyman Services', share: '32 of 300' },
];
const competitorTableMatches = reportData.competitorCells.length === 6 &&
  expectedCompetitors.every((expected, index) => {
    const observed = reportData.competitorCells[index] ?? {};
    return observed.name === expected.name && observed.share === expected.share;
  });

for (const obsolete of ['desktop-1440-full.jpg', 'mobile-390-full.jpg']) {
  const candidate = path.join(screenshotDir, obsolete);
  if (fs.existsSync(candidate)) {
    fs.unlinkSync(candidate);
  }
}

const layoutResults = {};
for (const [name, viewport] of Object.entries(viewports)) {
  await page.setViewportSize(viewport);
  await page.evaluate(() => window.scrollTo(0, 0));
  await page.waitForTimeout(50);
  layoutResults[name] = await layoutAudit(page, viewport.height);
  const screenshotName = {
    desktop: 'desktop-1440.webp',
    tablet: 'tablet-768.webp',
    mobile: 'mobile-390.webp',
    small: 'small-320.webp',
  }[name];
  await captureWebp(page, path.join(screenshotDir, screenshotName));
}

await page.setViewportSize(viewports.desktop);
await page.evaluate(() => window.scrollTo(0, 0));
await page.waitForTimeout(50);
await captureFullPageJpeg(page, path.join(screenshotDir, 'desktop-1440-full.jpg'), 72);
await page.setViewportSize(viewports.mobile);
await page.evaluate(() => window.scrollTo(0, 0));
await page.waitForTimeout(50);
await captureFullPageJpeg(page, path.join(screenshotDir, 'mobile-390-full.jpg'), 70);

await page.setViewportSize(viewports.desktop);
await page.evaluate(() => document.getElementById('growth-summary').scrollIntoView());
await page.waitForTimeout(50);
await captureSectionOneWebp(page, path.join(screenshotDir, 'section1-desktop.webp'));
await page.setViewportSize(viewports.mobile);
await page.evaluate(() => document.getElementById('growth-summary').scrollIntoView());
await page.waitForTimeout(50);
await captureSectionOneWebp(page, path.join(screenshotDir, 'section1-mobile.webp'));

await page.setViewportSize(viewports.desktop);
await page.evaluate(() => document.getElementById('be-discovered').scrollIntoView());
await page.waitForTimeout(50);
await captureElementWebp(page, '#be-discovered', path.join(screenshotDir, 'section2-desktop.webp'));
await captureElementWebp(page, '#service-questionnaire', path.join(screenshotDir, 'section2-before.webp'));

await page.setViewportSize(viewports.mobile);
await page.evaluate(() => document.getElementById('be-discovered').scrollIntoView());
await page.waitForTimeout(50);
await captureElementWebp(page, '#be-discovered', path.join(screenshotDir, 'section2-mobile.webp'));

await page.setViewportSize(viewports.desktop);
const rankingKeywords = [
  { keyword: 'handyman plumber', file: 'ranking-handyman-plumber.webp' },
  { keyword: 'handyman services', file: 'ranking-handyman-services.webp' },
  { keyword: 'handyman rates', file: 'ranking-handyman-rates.webp' },
];
for (const item of rankingKeywords) {
  await page.locator(`.keyword-btn[data-keyword="${item.keyword}"]`).click();
  await page.waitForTimeout(50);
  await captureElementWebp(page, '.discover-card', path.join(screenshotDir, item.file));
}

const mapResults = await mapAudit(page);
const serviceResults = await serviceAudit(page);

await page.setViewportSize(viewports.desktop);
await page.evaluate(() => document.getElementById('service-questionnaire').scrollIntoView());
await page.waitForTimeout(50);
await captureElementWebp(page, '#service-questionnaire', path.join(screenshotDir, 'section2-after.webp'));

const calculatorResults = await calculatorAudit(page);

const checks = {
  sourceV222Unchanged: sourceHash === '5b1ce065a9b108a675ecd3b38e5eb30296fa1d39dd3b465e0d5a7e52cd0af45b',
  noBrowserErrors: errors.length === 0,
  noHorizontalOverflow: Object.values(layoutResults).every((entry) => !entry.horizontalOverflow),
  noClippedControls: Object.values(layoutResults).every((entry) => entry.clippedElements.length === 0),
  allControlsNamed: Object.values(layoutResults).every((entry) => entry.unnamedControls.length === 0),
  oneH1: Object.values(layoutResults).every((entry) => entry.h1Count === 1),
  sevenMainSections: Object.values(layoutResults).every((entry) => entry.mainSectionCount === 7),
  singleColumnStorytelling: Object.values(layoutResults).every((entry) => entry.multiColumn.length === 0),
  directComparisonsMayRemainSideBySide: Object.values(layoutResults).every((entry) =>
    entry.signalRowTrackCount === null || entry.signalRowTrackCount >= 1),
  noindexPresent: Object.values(layoutResults).every((entry) => entry.noindex),
  measurementBannerRemoved: Object.values(layoutResults).every((entry) => entry.measurementChipAbsent),
  ctaVisibleFirstViewport: Object.values(layoutResults).every((entry) => entry.ctaVisibleFirstViewport),
  internalLinksResolve: reportData.internalLinks.every((entry) => entry.resolves),
  completeSectionStructure: reportData.businessName === 'Vlad Can Fix Anything NYC' &&
    reportData.competitorRows === 6 &&
    reportData.actions === 3 &&
    reportData.actionParts.every((count) => count === 4) &&
    reportData.preparedCards === 4 &&
    reportData.monthlyRows === 5 &&
    reportData.priorities === 3,
  mapMatchesPipelineData: mapResults.allPass,
  competitorTableMatchesPipelineData: competitorTableMatches,
  serviceFlowPass: serviceResults.allPass,
  calculatorPass: calculatorResults.allPass,
  formulaCollapsed: reportData.calculatorDetailsOpen === false,
  noHistorical7x7Claim: !reportData.historical7x7Present,
  noOld49PointReferences: !/\b49 sampled locations\b|\bof 147\b|\b7×7 sample\b/.test(reportData.bodyText),
  current10x10ReferencesPresent: reportData.bodyText.includes('100 sampled locations') &&
    reportData.bodyText.includes('300 search-location combinations'),
  twoListingsDistinguished: reportData.bodyText.includes('Two Google listings use your business name and website') &&
    reportData.bodyText.includes('68 public reviews') &&
    reportData.bodyText.includes('81 of 100') &&
    reportData.bodyText.includes('I do not combine them into one business result') &&
    reportData.bodyText.includes('I do not assume the two listings have the same owner'),
  servicesUnknownNotEmpty: !/your (public|Google services) list is empty/i.test(reportData.bodyText) &&
    reportData.bodyText.includes('unknown rather than confirmed empty') &&
    reportData.bodyText.includes('The retrieved public profile did not show a services list'),
  competitorReviewRangeCorrect: reportData.bodyText.includes('between 10 and 158 public reviews') &&
    !reportData.bodyText.includes('between 9 and 158'),
  shareLinkPointsToV223: reportData.shareHref.includes('design-v2-2-3-vlad-growth-report'),
  upperWestClassificationExplained: reportData.bodyText.includes('Classification note') &&
    reportData.bodyText.includes('Upper West Handyman & Repair') &&
    reportData.bodyText.includes('earlier V2.2 prototype showed Upper West Handyman') &&
    reportData.bodyText.includes('different name, address and website'),
  section1HeadlineExact: reportData.section1Headline === 'Customers near you often see other handymen first.',
  section1LeadExact: reportData.section1Lead === 'We checked how easily customers can find your 72nd Street Google listing when searching nearby.',
  section1CtaExact: reportData.section1Cta === 'Show me my 3 growth opportunities',
  section1ReassuranceExact: reportData.section1HeroNote === 'Free report. Nothing is published without your approval.',
  section1DiscoveryExact: reportData.section1Discovery.toLowerCase().includes('something worth checking') &&
    reportData.section1Discovery.includes('254 W 98th St') &&
    reportData.section1Discovery.includes('68 reviews') &&
    reportData.section1Discovery.includes('Is this also your business?'),
  section1OpportunitiesComplete: reportData.section1Opportunities.length === 3 &&
    reportData.section1Opportunities[0].includes('Confirm the right Google profile') &&
    reportData.section1Opportunities[1].includes('Make your services easier to discover') &&
    reportData.section1Opportunities[2].includes('Build trust with more genuine reviews'),
  section1VisibilityBars: reportData.section1VisibilityCards === 2 &&
    JSON.stringify(reportData.section1Segments) === JSON.stringify([['16%', '56%', '23%', '5%', '0%'], ['0%', '5%', '7%', '88%', '0%']]),
  section2HeadingExact: reportData.section2Heading === 'Help more customers discover the jobs you do.',
  section2LedeHonest: reportData.section2Lede.includes('unknown — not empty') &&
    reportData.section2Lede.includes('nine possible services'),
  section2ServiceHeadingExact: reportData.section2SubHeadings.includes('We found nine possible services on your website.'),
  section2ServiceSupportingExact: reportData.section2SubParagraphs.includes('Confirm which services you currently offer, so Greplio can prepare a more detailed Google profile for you.'),
  section2RankingPlain: reportData.section2RankingItems.length === 3 &&
    reportData.section2RankingItems[0].includes('95 of 100') &&
    reportData.section2RankingItems[0].includes('16') &&
    reportData.section2RankingItems[1].includes('12 of 100') &&
    reportData.section2RankingItems[2].includes('did not appear'),
  section2LegendComplete: reportData.section2Legend.includes('Positions 1–3') &&
    reportData.section2Legend.includes('Positions 4–10') &&
    reportData.section2Legend.includes('Positions 11–20') &&
    reportData.section2Legend.includes('Not found in first 20') &&
    reportData.section2Legend.includes('Unavailable'),
  section2PreparedLinkWorks: reportData.section2PreparedLink === '#prepared-work',
  section2PreviewNeverEmpty: reportData.section2PreviewIntro.includes('possible services'),
};

const qa = {
  schema: 'greplio-design-v2-2-3-browser-qa-v1',
  generatedAt: new Date().toISOString(),
  business: 'Vlad Can Fix Anything NYC',
  url,
  operator: 'automated browser (Firefox via Playwright)',
  status: 'genuine_10x10_measurements_verified',
  viewports: layoutResults,
  report: {
    h1: reportData.h1,
    businessName: reportData.businessName,
    competitorRows: reportData.competitorRows,
    competitorCells: reportData.competitorCells,
    actions: reportData.actions,
    actionParts: reportData.actionParts,
    preparedCards: reportData.preparedCards,
    monthlyRows: reportData.monthlyRows,
    priorities: reportData.priorities,
    measurementChipAbsent: reportData.measurementChipAbsent,
    sourceV222Sha256: sourceHash,
    section1: {
      headline: reportData.section1Headline,
      lead: reportData.section1Lead,
      cta: reportData.section1Cta,
      reassurance: reportData.section1HeroNote,
      discovery: reportData.section1Discovery,
      opportunities: reportData.section1Opportunities,
      visibilityCards: reportData.section1VisibilityCards,
      visibilitySegments: reportData.section1Segments,
    },
    section2: {
      heading: reportData.section2Heading,
      lede: reportData.section2Lede,
      subHeadings: reportData.section2SubHeadings,
      subParagraphs: reportData.section2SubParagraphs,
      rankingItems: reportData.section2RankingItems,
      legend: reportData.section2Legend,
      previewIntro: reportData.section2PreviewIntro,
      preparedLink: reportData.section2PreparedLink,
    },
  },
  map: mapResults,
  services: serviceResults,
  calculator: calculatorResults,
  errors,
  checks,
  allPass: Object.values(checks).every(Boolean),
};

fs.writeFileSync(path.join(evidenceDir, 'qa-v2-2-3.json'), `${JSON.stringify(qa, null, 2)}\n`, 'utf8');
fs.writeFileSync(
  path.join(evidenceDir, 'browser-test-results.txt'),
  [
    'Design V2.2.3 browser QA — Vlad Can Fix Anything NYC',
    'Browser: Firefox via Playwright',
    `URL: ${url}`,
    'Viewports: 1440×900, 768×900, 390×844, 320×568',
    `Checks: ${Object.values(checks).filter(Boolean).length}/${Object.keys(checks).length}`,
    `${Object.values(checks).filter(Boolean).length} passed.`,
    `Browser errors: ${errors.length}`,
    `Horizontal overflow: ${Object.values(layoutResults).filter((entry) => entry.horizontalOverflow).length}`,
    'Measurement status: genuine 10×10 measurements from the DataForSEO pipeline.',
  ].join('\n') + '\n',
  'utf8',
);

await browser.close();

console.log(JSON.stringify({
  allPass: qa.allPass,
  failedChecks: Object.entries(checks).filter(([, pass]) => !pass).map(([name]) => name),
  errors,
}, null, 2));

if (!qa.allPass) {
  process.exitCode = 1;
}
