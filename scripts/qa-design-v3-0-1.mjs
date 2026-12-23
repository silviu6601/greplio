#!/usr/bin/env node

import { createHash } from 'node:crypto';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(__dirname, '..');
const publicRoot = path.join(root, 'public');
const reportDir = path.join(publicRoot, 'design-v3-0-1-vlad-growth-report');
const evidenceDir = path.join(reportDir, 'evidence');
const screenshotDir = path.join(reportDir, 'screenshots');
const measurementsPath = path.join(publicRoot, 'design-v2-2-3-vlad-growth-report', 'evidence', 'measurements.json');

const viewports = {
  desktop: { width: 1440, height: 900 },
  tablet: { width: 768, height: 900 },
  mobile: { width: 390, height: 844 },
  small: { width: 320, height: 568 },
};

fs.mkdirSync(evidenceDir, { recursive: true });
fs.mkdirSync(screenshotDir, { recursive: true });

const reportUrl = `file://${path.join(reportDir, 'index.html')}`;
const reportHtml = fs.readFileSync(path.join(reportDir, 'index.html'), 'utf8');
const reportSha = createHash('sha256').update(reportHtml).digest('hex');
const measurements = JSON.parse(fs.readFileSync(measurementsPath, 'utf8'));

const expectedByKeyword = Object.fromEntries(
  Object.entries(measurements.per_keyword).map(([keyword, data]) => [
    keyword,
    {
      top3: data.top3,
      top10: data.positions_4_to_10,
      top20: data.positions_11_to_20,
      none: data.not_found_within_20,
      unavailable: data.provider_failures,
      found: data.found,
    },
  ]),
);

const convertWebp = async (page, targetPath, { fullPage = false, element = null } = {}) => {
  const tempPath = path.join(screenshotDir, `.tmp-${path.basename(targetPath)}.png`);
  if (element) {
    await element.screenshot({ path: tempPath });
  } else {
    await page.screenshot({ path: tempPath, fullPage });
  }
  const result = spawnSync('magick', [tempPath, '-quality', '84', `webp:${targetPath}`], { encoding: 'utf8' });
  if (fs.existsSync(tempPath)) fs.unlinkSync(tempPath);
  if (result.status !== 0) {
    throw new Error(`WebP conversion failed for ${targetPath}: ${result.stderr}`);
  }
};

const captureFullPageJpeg = async (page, targetPath, quality = 70) => {
  await page.screenshot({ path: targetPath, fullPage: true, type: 'jpeg', quality });
};

const sectionIds = [
  ['opening', 'section1-opening.webp'],
  ['decision', 'section2-decision.webp'],
  ['visibility', 'section3-visibility.webp'],
  ['competitors', 'section4-competitors.webp'],
  ['growth-actions', 'section5-moves.webp'],
  ['monthly', 'section6-monthly.webp'],
  ['break-even', 'section7-calculator.webp'],
  ['service-questionnaire', 'section8-questionnaire.webp'],
  ['get-started', 'section9-get-started.webp'],
  ['appendix', 'appendix.webp'],
];

const run = async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await browser.newPage({ viewport: viewports.desktop, locale: 'en-US' });
  const errors = [];
  page.on('console', (msg) => {
    if (msg.type() === 'error') errors.push(`console: ${msg.text()}`);
  });
  page.on('pageerror', (error) => errors.push(`pageerror: ${error.message}`));

  const viewportResults = {};

  for (const [name, viewport] of Object.entries(viewports)) {
    await page.setViewportSize(viewport);
    await page.goto(reportUrl, { waitUntil: 'load' });
    await page.waitForFunction(() => document.querySelectorAll('.map-point-group').length === 100);
    await page.waitForTimeout(100);

    const metrics = await page.evaluate(() => {
      const overflowing = [];
      const width = window.innerWidth;
      document.querySelectorAll('body *').forEach((el) => {
        const rect = el.getBoundingClientRect();
        if (rect.width > 0 && rect.right > width + 1 && getComputedStyle(el).position !== 'absolute') {
          overflowing.push(el.tagName + '.' + String(el.className).split(' ')[0]);
        }
      });
      const clipped = [];
      document.querySelectorAll('button, a, input, summary').forEach((el) => {
        const rect = el.getBoundingClientRect();
        if (rect.width === 0 || rect.height === 0) clipped.push(el.id || el.textContent?.trim()?.slice(0, 40) || el.tagName);
      });
      const unnamed = [];
      document.querySelectorAll('button, a, input, summary').forEach((el) => {
        const label = el.getAttribute('aria-label') || el.getAttribute('title') || el.textContent?.trim() || el.labels?.[0]?.textContent?.trim();
        if (!label) unnamed.push(el.id || el.tagName);
      });
      return {
        fullHeight: document.documentElement.scrollHeight,
        scrollWidth: document.documentElement.scrollWidth,
        overflowing,
        clipped,
        unnamed,
        h1Count: document.querySelectorAll('h1').length,
        mainSectionCount: document.querySelectorAll('main > section').length,
        noindex: document.querySelector('meta[name="robots"]')?.content.includes('noindex') ?? false,
      };
    });

    viewportResults[name] = {
      width: viewport.width,
      fullHeight: metrics.fullHeight,
      horizontalOverflow: metrics.scrollWidth > viewport.width + 1,
      overflowingElements: [...new Set(metrics.overflowing)].slice(0, 12),
      clippedElements: metrics.clipped,
      unnamedControls: metrics.unnamed,
      h1Count: metrics.h1Count,
      mainSectionCount: metrics.mainSectionCount,
      noindex: metrics.noindex,
    };
  }

  await page.setViewportSize(viewports.desktop);
  await page.goto(reportUrl, { waitUntil: 'load' });
  await page.waitForFunction(() => document.querySelectorAll('.map-point-group').length === 100);
  await page.waitForTimeout(100);

  await captureFullPageJpeg(page, path.join(screenshotDir, 'desktop-1440-full.jpg'));
  await convertWebp(page, path.join(screenshotDir, 'desktop-1440.webp'));

  const reportData = await page.evaluate(() => ({
    h1: document.querySelector('h1')?.textContent.trim(),
    businessName: document.querySelector('.business-identity-text strong')?.textContent.trim(),
    mainSectionCount: document.querySelectorAll('main > section').length,
    indicatorValues: [...document.querySelectorAll('.indicator-value strong')].map((el) => el.textContent.trim()),
    decisionRows: document.querySelectorAll('.decision-table tbody tr').length,
    competitorRows: document.querySelectorAll('.comparison-table tbody tr').length,
    actions: document.querySelectorAll('.growth-action').length,
    actionParts: [...document.querySelectorAll('.growth-action .action-details')].map((el) => el.children.length),
    preparedCards: document.querySelectorAll('.prepared-grid .prepared-card').length,
    monthlyRows: document.querySelectorAll('.monthly-table tbody tr').length,
    priorities: document.querySelectorAll('.priority-list li').length,
    openingCtaText: document.querySelector('#opening .hero-actions .btn')?.textContent.trim(),
    openingCtaHref: document.querySelector('#opening .hero-actions .btn')?.getAttribute('href'),
    ctaHref: document.querySelector('#get-started .btn-primary')?.getAttribute('href'),
    ctaText: document.querySelector('#get-started .btn-primary')?.textContent.trim(),
    legendCount: document.querySelectorAll('.legend').length,
    shapeCount: document.querySelectorAll('.shape').length,
    top3CoreCount: document.querySelectorAll('.map-point-top3-core').length,
    sectionWordCounts: [...document.querySelectorAll('main > section')].map((section) => ({
      id: section.id,
      words: (section.innerText || '').trim().split(/\s+/).filter(Boolean).length,
    })),
    totalVisibleWords: (document.querySelector('main')?.innerText || '').trim().split(/\s+/).filter(Boolean).length,
  }));

  await page.locator('.map-details').evaluate((el) => { el.open = true; });
  await page.waitForTimeout(100);

  const mapCases = [];
  for (const keyword of Object.keys(expectedByKeyword)) {
    await page.locator(`[data-keyword="${keyword}"]`).click();
    await page.waitForFunction(
      (kw) => document.querySelector(`[data-keyword="${kw}"]`)?.getAttribute('aria-pressed') === 'true' && document.querySelectorAll('.map-point-group').length === 100,
      keyword,
    );
    const observed = await page.evaluate(() => ({
      groups: document.querySelectorAll('.map-point-group').length,
      top3: Number(document.getElementById('stat-top3')?.textContent),
      top10: Number(document.getElementById('stat-top10')?.textContent),
      top20: Number(document.getElementById('stat-top20')?.textContent),
      none: Number(document.getElementById('stat-none')?.textContent),
      unavailable: Number(document.getElementById('stat-unavailable')?.textContent),
      labels: document.querySelectorAll('.map-point-group .map-point-label').length,
      pressed: document.querySelector('[data-keyword][aria-pressed="true"]')?.dataset.keyword,
    }));
    const expected = expectedByKeyword[keyword];
    mapCases.push({
      keyword,
      expected,
      observed,
      pass: observed.groups === 100
        && observed.top3 === expected.top3
        && observed.top10 === expected.top10
        && observed.top20 === expected.top20
        && observed.none === expected.none
        && observed.unavailable === expected.unavailable
        && observed.labels === expected.top3 + expected.top10 + expected.top20,
    });
    await convertWebp(page, path.join(screenshotDir, `ranking-${keyword.replace(/\s+/g, '-')}.webp`), { element: page.locator('#visibility') });
  }

  const services = await page.evaluate(() => {
    const boxes = [...document.querySelectorAll('#service-options input[type="checkbox"]')];
    const getState = () => ({
      confirmed: boxes.filter((box) => box.checked).map((box) => box.value),
      previewChips: [...document.querySelectorAll('#service-preview-list .service-chip')].map((chip) => chip.textContent.trim()),
      preparedChips: [...document.querySelectorAll('#prepared-services-preview .service-chip')].map((chip) => chip.textContent.trim()),
      preparedUnconfirmedCount: document.querySelectorAll('#prepared-services-preview .service-chip.unconfirmed').length,
      preparedOwnerProvidedChips: [...document.querySelectorAll('#prepared-services-preview .service-chip.owner-provided')].map((chip) => chip.textContent.trim()),
      serviceCount: document.getElementById('service-count').textContent,
      selectionStatus: document.getElementById('selection-status').textContent,
      preparedCount: document.getElementById('prepared-services-count').textContent,
      description: document.getElementById('prepared-description').textContent,
    });
    const result = {};
    result.initial = getState();
    boxes[0].click();
    boxes[0].dispatchEvent(new Event('change', { bubbles: true }));
    result.one = getState();
    boxes[1].click();
    boxes[1].dispatchEvent(new Event('change', { bubbles: true }));
    result.multiple = getState();
    const otherToggle = document.getElementById('other-service-toggle');
    const otherName = document.getElementById('other-service-name');
    otherToggle.click();
    otherToggle.dispatchEvent(new Event('change', { bubbles: true }));
    otherName.value = 'Drywall repair';
    otherName.dispatchEvent(new Event('input', { bubbles: true }));
    result.ownerProvided = getState();
    return result;
  });
  await page.waitForTimeout(50);

  const calculator = await page.evaluate(() => {
    const set = (revenue, cost) => {
      const rev = document.getElementById('job-revenue');
      const costEl = document.getElementById('direct-cost');
      rev.value = revenue;
      rev.dispatchEvent(new Event('input', { bubbles: true }));
      costEl.value = cost;
      costEl.dispatchEvent(new Event('input', { bubbles: true }));
      return {
        jobs: document.getElementById('break-even-jobs').textContent,
        invalid: document.getElementById('break-even-result').classList.contains('is-invalid'),
      };
    };
    return [
      { name: '150_minus_50', revenue: '150', cost: '50', expectedJobs: '1', expectValid: true, observed: set('150', '50') },
      { name: '200_minus_150', revenue: '200', cost: '150', expectedJobs: '2', expectValid: true, observed: set('200', '150') },
      { name: '99_minus_0', revenue: '99', cost: '0', expectedJobs: '1', expectValid: true, observed: set('99', '0') },
      { name: '100.01_minus_100', revenue: '100.01', cost: '100', expectedJobs: '9,900', expectValid: true, observed: set('100.01', '100') },
      { name: 'empty_revenue', revenue: '', cost: '50', expectedJobs: '—', expectValid: false, observed: set('', '50') },
      { name: 'zero_contribution', revenue: '50', cost: '50', expectedJobs: '—', expectValid: false, observed: set('50', '50') },
      { name: 'negative_contribution', revenue: '40', cost: '50', expectedJobs: '—', expectValid: false, observed: set('40', '50') },
    ].map((entry) => ({ ...entry, pass: entry.observed.jobs === entry.expectedJobs && entry.observed.invalid === !entry.expectValid }));
  });

  const internalLinks = await page.evaluate(() => [...document.querySelectorAll('a[href^="#"]')].map((a) => a.getAttribute('href')).filter((href) => href && href !== '#').map((href) => ({ href, exists: Boolean(document.querySelector(href)) })));

  await page.setViewportSize(viewports.tablet);
  await page.goto(reportUrl, { waitUntil: 'load' });
  await page.waitForFunction(() => document.querySelectorAll('.map-point-group').length === 100);
  await convertWebp(page, path.join(screenshotDir, 'tablet-768.webp'));

  await page.setViewportSize(viewports.mobile);
  await page.goto(reportUrl, { waitUntil: 'load' });
  await page.waitForFunction(() => document.querySelectorAll('.map-point-group').length === 100);
  await captureFullPageJpeg(page, path.join(screenshotDir, 'mobile-390-full.jpg'));
  await convertWebp(page, path.join(screenshotDir, 'mobile-390.webp'));

  await page.setViewportSize(viewports.small);
  await page.goto(reportUrl, { waitUntil: 'load' });
  await page.waitForFunction(() => document.querySelectorAll('.map-point-group').length === 100);
  await convertWebp(page, path.join(screenshotDir, 'small-320.webp'));

  await page.setViewportSize(viewports.desktop);
  await page.goto(reportUrl, { waitUntil: 'load' });
  await page.waitForFunction(() => document.querySelectorAll('.map-point-group').length === 100);
  for (const [id, file] of sectionIds) {
    await convertWebp(page, path.join(screenshotDir, file), { element: page.locator(`#${id}`) });
  }

  await browser.close();

  const qa = {
    schema: 'greplio-design-v3-0-1-browser-qa-v1',
    generatedAt: new Date().toISOString(),
    business: 'Vlad Can Fix Anything NYC',
    url: reportUrl,
    operator: 'automated browser (Chromium via Playwright)',
    testedReportSha256: reportSha,
    status: 'ready_for_independent_review',
    mobilePageLengthPx: viewportResults.mobile?.fullHeight,
    smallMobilePageLengthPx: viewportResults.small?.fullHeight,
    viewports: viewportResults,
    report: reportData,
    map: { cases: mapCases, allPass: mapCases.every((entry) => entry.pass) },
    services,
    calculator: { cases: calculator, allPass: calculator.every((entry) => entry.pass) },
    internalLinks: { links: internalLinks, allResolve: internalLinks.every((link) => link.exists) },
    errors,
    checks: {
      noBrowserErrors: errors.length === 0,
      noHorizontalOverflow: Object.values(viewportResults).every((entry) => !entry.horizontalOverflow),
      noClippedControls: Object.values(viewportResults).every((entry) => entry.clippedElements.length === 0),
      allControlsNamed: Object.values(viewportResults).every((entry) => entry.unnamedControls.length === 0),
      oneH1: Object.values(viewportResults).every((entry) => entry.h1Count === 1),
      reportSections: Object.values(viewportResults).every((entry) => entry.mainSectionCount === 10),
      noindexPresent: Object.values(viewportResults).every((entry) => entry.noindex),
      mapMatchesPipelineData: mapCases.every((entry) => entry.pass),
      competitorRows: reportData.competitorRows === 6,
      actions: reportData.actions === 3,
      actionParts: JSON.stringify(reportData.actionParts) === JSON.stringify([4, 4, 4]),
      preparedCards: reportData.preparedCards === 4,
      monthlyRows: reportData.monthlyRows === 5,
      priorities: reportData.priorities === 0,
      openingCtaVisible: reportData.openingCtaText === 'Show me my 3 growth opportunities' && reportData.openingCtaHref === '#growth-actions',
      noDuplicateLegends: reportData.legendCount === 1 && reportData.shapeCount === 0,
      top3MarkersHaveVisibleNumbers: reportData.top3CoreCount === 0,
      mapMarkersShowNumbers: mapCases.every((entry) => entry.observed.labels === entry.expected.top3 + entry.expected.top10 + entry.expected.top20),
      serviceFlowPass: services.initial.confirmed.length === 0
        && services.initial.preparedUnconfirmedCount === 9
        && services.one.confirmed.length === 1
        && services.multiple.confirmed.length === 2
        && services.one.description !== services.multiple.description
        && services.ownerProvided.preparedOwnerProvidedChips.length === 1
        && services.ownerProvided.description.includes('Drywall repair'),
      calculatorPass: calculator.every((entry) => entry.pass),
      internalLinksResolve: internalLinks.every((link) => link.exists),
      ctaIsCreateFreeAccount: reportData.ctaText === 'Create my free account',
      ctaHrefResolves: reportData.ctaHref === 'https://dev.greplio.com/register',
      threeIndicators: reportData.indicatorValues.length === 3,
      decisionRows: reportData.decisionRows === 6,
    },
    allPass: true,
  };

  qa.checks.allPass = Object.values(qa.checks).every((value) => value === true);
  qa.allPass = qa.checks.allPass && qa.map.allPass && qa.calculator.allPass;

  fs.writeFileSync(path.join(evidenceDir, 'qa-v3-0-1.json'), `${JSON.stringify(qa, null, 2)}\n`, 'utf8');
  const lines = [
    `Greplio Design V3.0.1 browser QA`,
    `Report SHA-256: ${reportSha}`,
    `Generated: ${qa.generatedAt}`,
    `Viewports: ${Object.keys(viewportResults).map((k) => `${k} ${viewportResults[k].width}px (${viewportResults[k].fullHeight}px tall)`) .join(', ')}`,
    `Errors: ${errors.length === 0 ? 'none' : errors.join(' | ')}`,
    `Horizontal overflow: ${qa.checks.noHorizontalOverflow ? 'none' : 'FOUND'}`,
    `Clipped controls: ${qa.checks.noClippedControls ? 'none' : 'FOUND'}`,
    `Unnamed controls: ${qa.checks.allControlsNamed ? 'none' : 'FOUND'}`,
    `Main sections: ${reportData.mainSectionCount} (9 report sections + appendix)`,
    `Mobile 390px page length: ${viewportResults.mobile?.fullHeight}px`,
    `Visible words (main): ${reportData.totalVisibleWords}`,
    `Map cases: ${mapCases.filter((entry) => entry.pass).length}/${mapCases.length} pass`,
    `Service flow: ${qa.checks.serviceFlowPass ? 'pass' : 'fail'}`,
    `Calculator cases: ${calculator.filter((entry) => entry.pass).length}/${calculator.length} pass`,
    `Internal links: ${internalLinks.filter((link) => link.exists).length}/${internalLinks.length} resolve`,
    `Overall: ${qa.allPass ? 'PASS' : 'FAIL'}`,
  ];
  fs.writeFileSync(path.join(evidenceDir, 'browser-test-results.txt'), `${lines.join('\n')}\n`, 'utf8');
  console.log(lines.join('\n'));
  process.exitCode = qa.allPass ? 0 : 1;
};

run().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
