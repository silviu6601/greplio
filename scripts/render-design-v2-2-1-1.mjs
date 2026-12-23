#!/usr/bin/env node

import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(__dirname, '..');
const publicRoot = path.join(root, 'public');
const sourcePath = path.join(publicRoot, 'design-v2-2-vlad-growth-report', 'index.html');
const measurementsDir = path.join(root, 'storage', 'app', 'v2-2-1-measurements');
const outputFolder = 'design-v2-2-1-1-vlad-growth-report';
const outputDir = path.join(publicRoot, outputFolder);
const evidenceDir = path.join(outputDir, 'evidence');

const readJson = (file) => JSON.parse(fs.readFileSync(path.join(measurementsDir, file), 'utf8'));
const scans = ['scan-handyman-services.json', 'scan-handyman-plumber.json', 'scan-handyman-rates.json'].map(readJson);
const businessInfo = readJson('business-info-vlad.json');
const sourceHtml = fs.readFileSync(sourcePath, 'utf8');
const sourceSha = createHash('sha256').update(sourceHtml).digest('hex');

const keywordOrder = ['handyman services', 'handyman plumber', 'handyman rates'];
const byKeyword = Object.fromEntries(scans.map((scan) => [scan.keyword, scan]));

const statsFor = (scan) => {
  const points = scan.points ?? [];
  let valid = 0;
  let found = 0;
  let top3 = 0;
  let top10 = 0;
  let unavailable = 0;

  for (const point of points) {
    if ((point.status ?? '') === 'provider_failure') {
      unavailable += 1;
      continue;
    }

    valid += 1;

    if (Number.isFinite(point.position)) {
      found += 1;
      if (point.position <= 3) top3 += 1;
      if (point.position <= 10) top10 += 1;
    }
  }

  return {
    found,
    top3,
    top10,
    top20: found - top10,
    none: valid - found,
    unavailable,
    valid,
    points,
  };
};

const stats = Object.fromEntries(keywordOrder.map((keyword) => [keyword, statsFor(byKeyword[keyword])]));

const grids = keywordOrder.map((keyword) => ({
  keyword,
  cells: byKeyword[keyword].points.map((point) => ({
    r: point.row,
    c: point.column,
    p: Number.isFinite(point.position) ? point.position : null,
  })),
}));

const firstScan = byKeyword[keywordOrder[0]];
const latRows = [...new Set(firstScan.points.map((point) => point.lat))].sort((a, b) => b - a);
const lngCols = [...new Set(firstScan.points.map((point) => point.lng))].sort((a, b) => a - b);

const excludeDuplicate = (competitor) => {
  const domain = String(competitor.domain ?? '').toLowerCase();
  const name = String(competitor.name ?? '').toLowerCase();

  return domain.includes('vladfix') || name.includes('vlad can fix');
};

const competitorAggregate = new Map();

for (const scan of scans) {
  for (const competitor of scan.competitors ?? []) {
    if (excludeDuplicate(competitor)) continue;

    const key = String(competitor.name ?? '').trim().toLowerCase();

    if (!competitorAggregate.has(key)) {
      competitorAggregate.set(key, {
        name: String(competitor.name ?? '').trim(),
        rating: competitor.rating ?? null,
        reviews: competitor.review_count ?? null,
        top3: 0,
        top10: 0,
      });
    }

    const row = competitorAggregate.get(key);
    row.top3 += Number(competitor.top_three_cells ?? 0);
    row.top10 += Number(competitor.top_ten_cells ?? 0);
    if (competitor.rating !== null && competitor.rating !== undefined) row.rating = competitor.rating;
    if (competitor.review_count !== null && competitor.review_count !== undefined) row.reviews = competitor.review_count;
  }
}

const competitors = [...competitorAggregate.values()]
  .sort((a, b) => b.top3 - a.top3 || b.top10 - a.top10 || a.name.localeCompare(b.name))
  .slice(0, 5);

const competitorReviewCounts = competitors
  .map((row) => Number(row.reviews))
  .filter((count) => Number.isFinite(count) && count > 0);
const competitorReviewMin = Math.min(...competitorReviewCounts);
const competitorReviewMax = Math.max(...competitorReviewCounts);

const auditedPlaceId = businessInfo.identity?.place_id;
const secondListing = (() => {
  const duplicateRows = [];

  for (const scan of scans) {
    for (const competitor of scan.competitors ?? []) {
      if (String(competitor.place_id ?? '') === auditedPlaceId) continue;

      const domain = String(competitor.domain ?? '').toLowerCase();
      const name = String(competitor.name ?? '').toLowerCase();

      if (domain.includes('vladfix') || name.includes('vlad can fix')) {
        duplicateRows.push({ keyword: scan.keyword, competitor });
      }
    }
  }

  const primary = duplicateRows[0]?.competitor;
  if (!primary) return null;

  return {
    place_id: primary.place_id,
    name: primary.name,
    address: primary.address,
    domain: primary.domain,
    rating: primary.rating,
    reviews: primary.review_count,
    per_keyword: Object.fromEntries(duplicateRows.map((entry) => [entry.keyword, {
      top3: Number(entry.competitor.top_three_cells ?? 0),
      top10: Number(entry.competitor.top_ten_cells ?? 0),
    }])),
  };
})();

const vladTop3 = keywordOrder.reduce((sum, keyword) => sum + stats[keyword].top3, 0);
const totalCombinations = keywordOrder.length * 100;
const percent = (count) => Math.round((count / totalCombinations) * 100);
const barWidth = (count) => `${((count / totalCombinations) * 100).toFixed(2)}%`;
const ratingText = (rating) => (rating === null || rating === undefined ? '—' : Number(rating).toFixed(1));

const youRow = (count) => `
            <tr class="you-row">
              <td data-label="Business">
                <span class="business-cell"><strong>Vlad Can Fix Anything NYC</strong><small>Your business</small></span>
              </td>
              <td data-label="Google rating">${ratingText(businessInfo.rating?.value)}</td>
              <td data-label="Reviews">${businessInfo.rating?.votes_count ?? 1}</td>
              <td data-label="Top-three appearances">
                <span class="share-cell">
                  <span class="share-value"><strong>${count} of ${totalCombinations}</strong><span>${percent(count)}%</span></span>
                  <span class="share-bar" role="img" aria-label="Vlad Can Fix Anything NYC: ${count} of ${totalCombinations} top-three appearances, ${percent(count)} percent"><span style="width:${barWidth(count)}"></span></span>
                </span>
              </td>
            </tr>`;

const competitorRow = (row) => `
            <tr>
              <td data-label="Business">${row.name}</td>
              <td data-label="Google rating">${ratingText(row.rating)}</td>
              <td data-label="Reviews">${row.reviews ?? '—'}</td>
              <td data-label="Top-three appearances">
                <span class="share-cell">
                  <span class="share-value"><strong>${row.top3} of ${totalCombinations}</strong><span>${percent(row.top3)}%</span></span>
                  <span class="share-bar" role="img" aria-label="${row.name}: ${row.top3} of ${totalCombinations} top-three appearances, ${percent(row.top3)} percent"><span style="width:${barWidth(row.top3)}"></span></span>
                </span>
              </td>
            </tr>`;

const tbody = `<tbody>${youRow(vladTop3)}${competitors.map(competitorRow).join('')}
            </tbody>`;

const replacementCss = `
  /* V2.2.1: single-column storytelling; side-by-side only for direct data comparisons. */
  @media (min-width: 760px) {
    .discovery-grid, .insight-grid, .prepared-grid, .management-grid, .progress-grid,
    .service-columns, .action-details, .calculator-grid {
      grid-template-columns: 1fr !important;
    }
  }
  @media (min-width: 900px) {
    .discovery-grid { grid-template-columns: 1fr !important; }
  }
`;

const replaceExact = (html, oldText, newText) => {
  if (!html.includes(oldText)) {
    throw new Error(`Replacement target not found: ${JSON.stringify(oldText.slice(0, 80))}`);
  }

  return html.replace(oldText, newText);
};

const replaceAll = (html, oldText, newText) => {
  if (!html.includes(oldText)) {
    throw new Error(`Replacement target not found: ${JSON.stringify(oldText.slice(0, 80))}`);
  }

  return html.split(oldText).join(newText);
};

let html = sourceHtml;

html = replaceExact(html, '<title>Business Growth Report — Vlad Can Fix Anything NYC | Greplio</title>',
  '<title>Business Growth Report — Vlad Can Fix Anything NYC | V2.2.1.1 (Genuine 10×10)</title>');
html = replaceExact(html,
  '<meta name="description" content="A concise customer acquisition plan for Vlad Can Fix Anything NYC, based on public Google Maps and profile evidence observed 20 December 2026.">',
  '<meta name="description" content="A concise customer acquisition plan for Vlad Can Fix Anything NYC, based on genuine 10×10 Google Maps and profile evidence observed 23 December 2026.">\n<meta name="robots" content="noindex, nofollow, noarchive">');
html = replaceExact(html, 'Public data · Observed 20 December 2026 · Design V2.2',
  'Public data · Observed 23 December 2026 · Design V2.2.1.1');
html = replaceExact(html, '</style>', `${replacementCss}\n</style>`);

html = replaceExact(html,
  '      </div>\n\n      <div class="card opening-panel">',
  '      </div>\n\n      <div class="card opening-panel">');

const plumber = stats['handyman plumber'];
const services = stats['handyman services'];

html = replaceExact(html,
  '<div class="signal-count"><span>42</span><small>of 49 sampled locations appeared in the first 20</small></div>',
  `<div class="signal-count"><span>${plumber.found}</span><small>of 100 sampled locations appeared in the first 20</small></div>`);
html = replaceExact(html, '<div class="signal-sub"><strong>8</strong> in the top 3</div>',
  `<div class="signal-sub"><strong>${plumber.top3}</strong> in the top 3</div>`);
html = replaceExact(html,
  'aria-label="handyman plumber: 8 positions 1 to 3, 14 positions 4 to 10, 20 positions 11 to 20, and 7 not found in the first 20"',
  `aria-label="handyman plumber: ${plumber.top3} positions 1 to 3, ${plumber.top10 - plumber.top3} positions 4 to 10, ${plumber.top20} positions 11 to 20, and ${plumber.none} not found in the first 20"`);
html = replaceExact(html, '<strong>8</strong> positions 1–3</span>', `<strong>${plumber.top3}</strong> positions 1–3</span>`);
html = replaceExact(html, '<strong>14</strong> positions 4–10</span>', `<strong>${plumber.top10 - plumber.top3}</strong> positions 4–10</span>`);
html = replaceExact(html, '<strong>20</strong> positions 11–20</span>', `<strong>${plumber.top20}</strong> positions 11–20</span>`);
html = replaceExact(html, '<strong>7</strong> not found in first 20</span>', `<strong>${plumber.none}</strong> not found in first 20</span>`);

html = replaceExact(html,
  '<div class="signal-count"><span>4</span><small>of 49 sampled locations appeared in the first 20</small></div>',
  `<div class="signal-count"><span>${services.found}</span><small>of 100 sampled locations appeared in the first 20</small></div>`);
html = replaceExact(html,
  'aria-label="handyman services: 0 positions 1 to 3, 1 position 4 to 10, 3 positions 11 to 20, and 45 not found in the first 20"',
  `aria-label="handyman services: ${services.top3} positions 1 to 3, ${services.top10 - services.top3} positions 4 to 10, ${services.top20} positions 11 to 20, and ${services.none} not found in the first 20"`);
html = replaceExact(html, '<strong>1</strong> position 4–10</span>', `<strong>${services.top10 - services.top3}</strong> positions 4–10</span>`);
html = replaceExact(html, '<strong>3</strong> positions 11–20</span>', `<strong>${services.top20}</strong> positions 11–20</span>`);
html = replaceExact(html, '<strong>45</strong> not found in first 20</span>', `<strong>${services.none}</strong> not found in first 20</span>`);

html = replaceExact(html,
  '<p class="opening-method">Historical 7×7 sample · 49 Google Maps locations per search · observed 20 December 2026. These are ranking appearances, not how many customers saw you.</p>',
  '<p class="opening-method">Genuine 10×10 sample · 100 Google Maps locations per search · observed 23 December 2026. These are ranking appearances, not how many customers saw you.</p>');

html = replaceExact(html,
  'Coordinate grid for handyman plumber: 8 positions 1 to 3, 14 positions 4 to 10, 20 positions 11 to 20, 7 not found within the first 20, and 0 unavailable measurements across 49 sampled locations.',
  `Coordinate grid for handyman plumber: ${plumber.top3} positions 1 to 3, ${plumber.top10 - plumber.top3} positions 4 to 10, ${plumber.top20} positions 11 to 20, ${plumber.none} not found within the first 20, and ${plumber.unavailable} unavailable measurements across 100 sampled locations.`);
html = replaceExact(html, '<strong id="stat-top3">8</strong>', `<strong id="stat-top3">${plumber.top3}</strong>`);
html = replaceExact(html, '<strong id="stat-top10">14</strong>', `<strong id="stat-top10">${plumber.top10 - plumber.top3}</strong>`);
html = replaceExact(html, '<strong id="stat-top20">20</strong>', `<strong id="stat-top20">${plumber.top20}</strong>`);
html = replaceExact(html, '<strong id="stat-none">7</strong>', `<strong id="stat-none">${plumber.none}</strong>`);
html = replaceExact(html,
  'Handyman plumber: the listing appeared in 42 of 49 sampled locations, with 8 in positions 1–3, 14 in positions 4–10, 20 in positions 11–20 and 0 unavailable measurements.',
  `Handyman plumber: the listing appeared in ${plumber.found} of 100 sampled locations, with ${plumber.top3} in positions 1–3, ${plumber.top10 - plumber.top3} in positions 4–10, ${plumber.top20} in positions 11–20 and ${plumber.unavailable} unavailable measurements.`);

html = replaceExact(html, 'the same retained sampled searches', 'the same measured searches');
html = replaceExact(html,
  'Vlad Can Fix Anything NYC compared with five relevant competitors using Google rating, public reviews and sampled top-three appearances out of 147 search-location combinations.',
  `Vlad Can Fix Anything NYC compared with five relevant competitors using Google rating, public reviews and sampled top-three appearances out of ${totalCombinations} search-location combinations.`);

{
  const start = html.indexOf('<tbody>');
  const end = html.indexOf('</tbody>', start) + '</tbody>'.length;

  if (start === -1 || end <= start) {
    throw new Error('Competitor table tbody not found.');
  }

  html = html.slice(0, start) + tbody + html.slice(end);
}

html = replaceExact(html,
  '<p class="table-note">Top three means positions 1–3 in 3 searches × 49 sampled locations = 147 search-location combinations. This is the retained historical 7×7 sample from 20 December 2026. These are sampled Google Maps ranking appearances, not how many customers saw each business.</p>',
  `<p class="table-note">Top three means positions 1–3 in 3 searches × 100 sampled locations = ${totalCombinations} search-location combinations. This is the genuine 10×10 sample from 23 December 2026. These are sampled Google Maps ranking appearances, not how many customers saw each business.</p>`);

html = replaceExact(html,
  `      <div class="duplicate-note">
        <span class="status-chip status-attention">Possible duplicate · needs your confirmation</span>
        <h3>Upper West Handyman &amp; Repair</h3>
        <p>This nearby listing has 4.9 stars and 76 public reviews and may be another listing for your business. Public data cannot confirm ownership. Please confirm whether it is yours; if it is, reviews and visibility may be split between two profiles. It is not counted as one of the five competitors in the table.</p>
      </div>`,
  `      <div class="duplicate-note">
        <span class="status-chip status-attention">Possible duplicate · needs your confirmation</span>
        <h3>Vlad Can Fix Anything NYC · 254 W 98th St</h3>
        <p>This second listing carries your business name and website and shows 5.0 stars with 68 public reviews. It may be a duplicate of your verified 158 W 72nd St listing, or a second location. Public data cannot confirm ownership. It is not counted as one of the five competitors in the table.</p>
      </div>`);

html = replaceExact(html,
  '<li>Is <strong>Upper West Handyman &amp; Repair</strong> at 164 W 76th St another listing for your business?</li>',
  '<li>Is <strong>Vlad Can Fix Anything NYC</strong> at 254 W 98th St (same name and website) another listing for your business?</li>');

html = replaceExact(html,
  'Your Google services list is empty. You appeared in 42 of 49 sampled locations for “handyman plumber,” 4 of 49 for “handyman services,” and 0 of 49 for “handyman rates.” Your website supports nine services for you to confirm.',
  `Your Google services list is empty. You appeared in ${stats['handyman plumber'].found} of 100 sampled locations for “handyman plumber,” ${stats['handyman services'].found} of 100 for “handyman services,” and 0 of 100 for “handyman rates.” Your website supports nine services for you to confirm.`);

html = replaceExact(html,
  'Your Google listing shows 158 W 72nd St and 917-214-2054. Your website shows 254 West 98th Street and 646-504-3330. Upper West Handyman &amp; Repair may also be another listing for your business.',
  'Your Google listing shows 158 W 72nd St and 917-214-2054. A second Google listing with your name and website appears at 254 W 98th St (rated 5.0 with 68 reviews). Your website, when last observed on 20 December, showed 254 West 98th Street and 646-504-3330.');
html = replaceExact(html,
  'Confirm the current phone number and address, and tell me whether Upper West Handyman &amp; Repair is your second listing.',
  'Confirm the current phone number and address, and tell me whether the second listing at 254 W 98th St is yours.');

html = replaceExact(html,
  'Public data observed 20 December 2026 for Vlad Can Fix Anything NYC. The 147 sampled search-location combinations come from three searches × 49 locations, depth 20, desktop, English, about 5 km. They are a historical 7×7 sample, not customer impressions. Greplio does not guarantee rankings, reviews, customers or revenue.',
  `Public data observed 23 December 2026 for Vlad Can Fix Anything NYC. The ${totalCombinations} sampled search-location combinations come from three searches × 100 locations, depth 20, desktop, English, about 5 km. They are a genuine 10×10 sample, not customer impressions. Greplio does not guarantee rankings, reviews, customers or revenue.`);

html = replaceExact(html, '<p><strong>Greplio</strong> · Design prototype V2.2 · Business Growth Report</p>',
  '<p><strong>Greplio</strong> · Design V2.2.1.1 · Business Growth Report</p>');

html = html.replace(/const GRIDS = \[.*?\];/s, `const GRIDS = ${JSON.stringify(grids)};`);
html = replaceExact(html,
  'const LATITUDES_BY_ROW = [40.822944, 40.807972, 40.793, 40.778028, 40.763056, 40.748084, 40.733113];',
  `const LATITUDES_BY_ROW = ${JSON.stringify(latRows)};`);
html = replaceExact(html,
  'const LONGITUDES_BY_COLUMN = [-74.040286, -74.020514, -74.000743, -73.980971, -73.9612, -73.941428, -73.921657];',
  `const LONGITUDES_BY_COLUMN = ${JSON.stringify(lngCols)};`);
html = replaceExact(html,
  'const BOUNDS = { north: LATITUDES_BY_ROW[0], south: LATITUDES_BY_ROW[6], west: LONGITUDES_BY_COLUMN[0], east: LONGITUDES_BY_COLUMN[6] };',
  'const BOUNDS = { north: LATITUDES_BY_ROW[0], south: LATITUDES_BY_ROW[9], west: LONGITUDES_BY_COLUMN[0], east: LONGITUDES_BY_COLUMN[9] };');
html = replaceExact(html,
  'const CENTER = [LATITUDES_BY_ROW[3], LONGITUDES_BY_COLUMN[3]];',
  'const CENTER = [40.778028, -73.980971];');
html = replaceExact(html, 'for (let row = 0; row < 7; row++)', 'for (let row = 0; row < 10; row++)');
html = replaceExact(html, 'for (let column = 0; column < 7; column++)', 'for (let column = 0; column < 10; column++)');

html = replaceAll(html, 'of 49 sampled locations', 'of 100 sampled locations');
html = replaceAll(html, 'at any of the 49 sampled locations', 'at any of the 100 sampled locations');
html = replaceAll(html, 'across 49 sampled locations', 'across 100 sampled locations');

// V2.2.1.1 baseline corrections. These are factual corrections on top of the
// complete V2.2.1 report; no section is redesigned and no measurement is changed.
html = replaceExact(html,
  '<p><strong>Make your Google services list complete.</strong> Your public list is empty. I found nine website-derived service suggestions; none is confirmed until you select it.</p>',
  '<p><strong>Make your services discoverable.</strong> The retrieved public profile did not show a services list. That is unknown, not confirmed empty. I found nine website-derived service suggestions; none is confirmed until you select it.</p>');
html = replaceExact(html,
  '<p class="section-lede">Your Google services list is empty. I found nine services on your website and prepared a list for you to confirm.</p>',
  '<p class="section-lede">The retrieved public profile did not show a services list, so that is unknown rather than confirmed empty. I found nine services on your website and prepared a list for you to confirm.</p>');
html = replaceExact(html,
  '<dd>Your Google services list is empty. You appeared in 95 of 100 sampled locations for “handyman plumber,” 12 of 100 for “handyman services,” and 0 of 100 for “handyman rates.” Your website supports nine services for you to confirm.</dd>',
  '<dd>The retrieved public profile did not show a services list, so that is unknown rather than confirmed empty. You appeared in 95 of 100 sampled locations for “handyman plumber,” 12 of 100 for “handyman services,” and 0 of 100 for “handyman rates.” Your website supports nine services for you to confirm.</dd>');
html = replaceExact(html,
  '<dd>A clear service list helps a customer understand whether their job fits before they call. Google says complete, detailed information can help match a profile to a search; the sample does not prove the empty list caused the visibility gap.</dd>',
  '<dd>A clear service list helps a customer understand whether their job fits before they call. Google says complete, detailed information can help match a profile to a search; the sample does not prove the unshown list caused the visibility gap.</dd>');

html = replaceExact(html,
  '<p class="table-note">Top three means positions 1–3 in 3 searches × 100 sampled locations = 300 search-location combinations. This is the genuine 10×10 sample from 23 December 2026. These are sampled Google Maps ranking appearances, not how many customers saw each business.</p>',
  `<p class="table-note">Top three means positions 1–3 in 3 searches × 100 sampled locations = ${totalCombinations} search-location combinations. This is the genuine 10×10 sample from 23 December 2026. These are sampled Google Maps ranking appearances, not how many customers saw each business.</p>
      <p class="table-note">Classification note: the earlier V2.2 prototype showed Upper West Handyman &amp; Repair as a possible duplicate. It now appears in the comparison table because public records show a different name, address and website (upperwesthandymanrepair.com). Public data cannot confirm common ownership, so it is compared as a separately listed business, not as proof of separate ownership.</p>`);

html = replaceExact(html,
  'The five competitors in the table have between 9 and 158 public reviews.',
  `The five competitors in the table have between ${competitorReviewMin} and ${competitorReviewMax} public reviews.`);

const secondListingPlumber = secondListing?.per_keyword?.['handyman plumber'] ?? { top3: 0, top10: 0 };
const secondListingNote = `      <div class="duplicate-note">
        <span class="status-chip status-attention">Two listings · ownership not assumed</span>
        <h3>Two Google listings use your business name and website</h3>
        <ul>
          <li><strong>158 W 72nd St — the listing measured in this report.</strong> 5.0 stars with 1 public review. For “handyman plumber” it appeared in the top three in 16 of 100 sampled locations, and 16 of 300 across all three measured searches.</li>
          <li><strong>254 W 98th St — a second listing with the same name and website.</strong> 5.0 stars with 68 public reviews. For “handyman plumber” it appeared in the top three in ${secondListingPlumber.top3} of 100 sampled locations. It was not in the captured top-20 competitor results for the other two measured searches.</li>
        </ul>
        <p>These are separate listing-level measurements. I do not combine them into one business result and I do not assume the two listings have the same owner. The comparison table reports only the audited 158 W 72nd St listing.</p>
      </div>`;
html = replaceExact(html,
  `      <div class="duplicate-note">
        <span class="status-chip status-attention">Possible duplicate · needs your confirmation</span>
        <h3>Vlad Can Fix Anything NYC · 254 W 98th St</h3>
        <p>This second listing carries your business name and website and shows 5.0 stars with 68 public reviews. It may be a duplicate of your verified 158 W 72nd St listing, or a second location. Public data cannot confirm ownership. It is not counted as one of the five competitors in the table.</p>
      </div>`,
  secondListingNote);

html = replaceExact(html,
  'Your Google listing shows 158 W 72nd St and 917-214-2054. A second Google listing with your name and website appears at 254 W 98th St (rated 5.0 with 68 reviews). Your website, when last observed on 20 December, showed 254 West 98th Street and 646-504-3330.',
  'Your Google listing shows 158 W 72nd St and 917-214-2054. A second Google listing with the same name and website appears at 254 W 98th St (rated 5.0 with 68 reviews); public data cannot confirm whether it has the same owner. Your website, when last observed on 20 December, showed 254 West 98th Street and 646-504-3330.');
html = replaceExact(html,
  'Confirm the current phone number and address, and tell me whether the second listing at 254 W 98th St is yours.',
  'Confirm the current phone number and address, and tell me whether the second listing at 254 W 98th St is yours. I will not assume it is unless you confirm it.');

html = replaceExact(html,
  'https%3A%2F%2Fdev.greplio.com%2Fdesign-v2-2-vlad-growth-report%2Findex.html',
  'https%3A%2F%2Fdev.greplio.com%2Fdesign-v2-2-1-1-vlad-growth-report%2Findex.html');

fs.mkdirSync(evidenceDir, { recursive: true });
fs.writeFileSync(path.join(outputDir, 'index.html'), html);

const measurementEvidence = {
  schema: 'greplio-design-v2-2-1-1-measurements-v1',
  generated_at: new Date().toISOString(),
  business: 'Vlad Can Fix Anything NYC',
  report_version: 'V2.2.1.1',
  baseline_report_version: 'V2.2.1',
  verified_identity: {
    place_id: businessInfo.identity?.place_id,
    cid: businessInfo.identity?.cid,
    title: businessInfo.title,
    address: businessInfo.address,
    phone: businessInfo.phone,
    website: businessInfo.url,
    rating: businessInfo.rating,
    services_status: businessInfo.services === null ? 'unknown' : 'present',
  },
  scan_profile: {
    grid: '10x10',
    points_per_keyword: 100,
    total_combinations: totalCombinations,
    centre: { latitude: 40.778028, longitude: -73.980971 },
    radius_meters: 5000,
    depth: 20,
    device: 'desktop',
    os: 'windows',
    language: 'en',
    country: 'US',
    provider: 'DataForSEO',
  },
  per_keyword: Object.fromEntries(keywordOrder.map((keyword) => [keyword, {
    found: stats[keyword].found,
    top3: stats[keyword].top3,
    positions_4_to_10: stats[keyword].top10 - stats[keyword].top3,
    positions_11_to_20: stats[keyword].top20,
    not_found_within_20: stats[keyword].none,
    provider_failures: stats[keyword].unavailable,
    valid_points: stats[keyword].valid,
    observed_at: byKeyword[keyword].observed_at,
    cost_usd: byKeyword[keyword].cost_usd,
  }])),
  business_summary: {
    top3_total: vladTop3,
    top10_total: keywordOrder.reduce((sum, keyword) => sum + stats[keyword].top10, 0),
    found_total: keywordOrder.reduce((sum, keyword) => sum + stats[keyword].found, 0),
    notes: 'Business-level totals describe only the audited 158 W 72nd St listing. The second listing with the same name/website is reported separately and is not merged into these totals.',
  },
  competitor_table: [
    {
      name: 'Vlad Can Fix Anything NYC',
      is_business: true,
      rating: businessInfo.rating?.value,
      reviews: businessInfo.rating?.votes_count,
      top3: vladTop3,
    },
    ...competitors.map((row) => ({
      name: row.name,
      is_business: false,
      rating: row.rating,
      reviews: row.reviews,
      top3: row.top3,
      top10: row.top10,
    })),
  ],
  excluded_duplicate: secondListing
    ? {
        name: secondListing.name,
        address: secondListing.address,
        domain: secondListing.domain,
        place_id: secondListing.place_id,
        rating: secondListing.rating,
        reviews: secondListing.reviews,
        per_keyword: secondListing.per_keyword,
        reason: 'Same business name and website as the verified listing; reported separately at listing level, not merged and not counted as a competitor.',
      }
    : null,
  competitor_review_range: {
    min: competitorReviewMin,
    max: competitorReviewMax,
    source: 'computed from the five competitor rows in the comparison table',
  },
  corrections: [
    'Distinguish the two Vlad listings at listing level; ownership is not assumed.',
    'Treat the null Google services field as unknown, not empty.',
    'Compute the competitor review range dynamically from the five displayed competitors.',
    'Point the report-sharing link at the V2.2.1.1 report.',
    'Explain the Upper West Handyman & Repair classification change from possible duplicate to separately listed comparison business.',
    'Remove the redundant technical measurement banner; measurement details remain in evidence.',
  ],
};

fs.writeFileSync(path.join(evidenceDir, 'measurements.json'), `${JSON.stringify(measurementEvidence, null, 2)}\n`);

console.log(JSON.stringify({
  source_sha256: sourceSha,
  output: path.join(outputDir, 'index.html'),
  output_sha256: createHash('sha256').update(html).digest('hex'),
  per_keyword: Object.fromEntries(keywordOrder.map((keyword) => [keyword, {
    found: stats[keyword].found,
    top3: stats[keyword].top3,
    top10: stats[keyword].top10,
    top20: stats[keyword].top20,
    none: stats[keyword].none,
    unavailable: stats[keyword].unavailable,
  }])),
  vlad_top3_total: vladTop3,
  competitors: competitors.map((row) => row.name),
}, null, 2));
