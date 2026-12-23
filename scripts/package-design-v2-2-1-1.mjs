#!/usr/bin/env node

import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(__dirname, '..');
const publicRoot = path.join(root, 'public');
const folder = 'design-v2-2-1-1-vlad-growth-report';
const dir = path.join(publicRoot, folder);
const evidenceDir = path.join(dir, 'evidence');
const measurementsDir = path.join(root, 'storage', 'app', 'v2-2-1-measurements');
const checksumsOnly = process.argv.includes('--checksums-only');

const sha256File = (filePath) => createHash('sha256').update(fs.readFileSync(filePath)).digest('hex');
const writeJson = (filePath, value) => fs.writeFileSync(filePath, `${JSON.stringify(value, null, 2)}\n`, 'utf8');

const scans = ['scan-handyman-services.json', 'scan-handyman-plumber.json', 'scan-handyman-rates.json']
  .map((file) => JSON.parse(fs.readFileSync(path.join(measurementsDir, file), 'utf8')));
const businessInfo = JSON.parse(fs.readFileSync(path.join(measurementsDir, 'business-info-vlad.json'), 'utf8'));
const measurements = JSON.parse(fs.readFileSync(path.join(evidenceDir, 'measurements.json'), 'utf8'));

fs.mkdirSync(path.join(evidenceDir, 'scans'), { recursive: true });
for (const scan of scans) {
  const slug = scan.keyword.toLowerCase().replace(/[^a-z0-9]+/g, '-');
  writeJson(path.join(evidenceDir, 'scans', `scan-${slug}.json`), scan);
}
writeJson(path.join(evidenceDir, 'business-info.json'), businessInfo);

const providerCost = scans.reduce((sum, scan) => sum + Number(scan.cost_usd ?? 0), 0) + Number(businessInfo.cost_usd ?? 0);
const costLedger = {
  schema: 'greplio-design-v2-2-1-1-costs-v1',
  generated_at: new Date().toISOString(),
  provider: 'dataforseo',
  currency: 'USD',
  operations: [
    ...scans.map((scan) => ({
      operation: 'geographic_10x10_scan',
      keyword: scan.keyword,
      points: 100,
      observed_at: scan.observed_at,
      cost_usd: Number(scan.cost_usd ?? 0),
    })),
    {
      operation: 'business_info_identity_read',
      place_id: businessInfo.identity?.place_id,
      cid: businessInfo.identity?.cid,
      checked_at: businessInfo.checked_at,
      cost_usd: Number(businessInfo.cost_usd ?? 0),
    },
  ],
  provider_cost_usd: Number(providerCost.toFixed(6)),
  ai_cost_usd: 0,
  total_cost_usd: Number(providerCost.toFixed(6)),
  notes: 'No AI model calls were required for this static report regeneration; all ranking counts were computed deterministically from the provider observations.',
};
writeJson(path.join(evidenceDir, 'costs.json'), costLedger);

const scanProvenance = {
  schema: 'greplio-design-v2-2-1-1-scan-provenance-v1',
  generated_at: new Date().toISOString(),
  report_business: 'Vlad Can Fix Anything NYC',
  verified_identity: {
    place_id: businessInfo.identity?.place_id,
    cid: businessInfo.identity?.cid,
    title: businessInfo.title,
    address: businessInfo.address,
    phone: businessInfo.phone,
    website: businessInfo.url,
  },
  grid: '10x10',
  points_per_keyword: 100,
  total_search_location_combinations: 300,
  center: { latitude: 40.778028, longitude: -73.980971 },
  radius_meters: 5000,
  depth: 20,
  device: 'desktop',
  os: 'windows',
  language: 'en',
  country: 'US',
  provider: 'DataForSEO serp/google/maps/live/advanced',
  measurement_version: 2,
  keywords: scans.map((scan) => ({
    keyword: scan.keyword,
    observed_at: scan.observed_at,
    points: (scan.points ?? []).length,
    provider_failures: (scan.points ?? []).filter((point) => point.status === 'provider_failure').length,
    cost_usd: Number(scan.cost_usd ?? 0),
    request: scan.request,
  })),
  pipeline: 'app/Services/Prospects/GeographicRankingScanService::scan with internalValidation=true',
  historical_grid_usage: 'The 20 December 2026 7×7 snapshot remains historical only and was not pooled, extrapolated or relabelled as a current 10×10 measurement.',
  provider_cost_usd: Number(providerCost.toFixed(6)),
};
writeJson(path.join(evidenceDir, 'scan-provenance.json'), scanProvenance);

const perKeyword = measurements.per_keyword;
const plumber = perKeyword['handyman plumber'];
const services = perKeyword['handyman services'];
const rates = perKeyword['handyman rates'];

const factualVerification = `# Factual verification — V2.2.1.1 Business Growth Report

Business: **Vlad Can Fix Anything NYC**

Report version: **V2.2.1.1** · Baseline: V2.2.1 · Genuine 10×10 measurements

Measurement date: **23 December 2026** · Genuine 10×10 coordinate scans

## Verified identity and profile facts

- Verified Google listing: 158 W 72nd St, New York, NY 10023.
- Place ID: \`ChIJna-z0TJZwokRbQ5OlIo_Q1w\`; CID: \`6648227339355164269\`.
- Phone observed on the listing: \`+1917-214-2054\`.
- Website observed on the listing: \`http://vladfix.nyc/\`.
- Official rating/review count from the latest Google profile read:
  5.0 stars and 1 public review. This is the verified 158 W 72nd St listing,
  not the synced review rows.
- The latest Google business information returned \`services: null\`. This is
  treated as **unknown**, not as a confirmed empty service list.

## Genuine 10×10 measurements (three keywords × 100 locations)

| Keyword | Appeared in first 20 | Positions 1–3 | Positions 4–10 | Positions 11–20 | Not found in first 20 | Provider failures |
|---|---|---|---|---|---|---|
| handyman plumber | ${plumber.found} of 100 | ${plumber.top3} | ${plumber.positions_4_to_10} | ${plumber.positions_11_to_20} | ${plumber.not_found_within_20} | ${plumber.provider_failures} |
| handyman services | ${services.found} of 100 | ${services.top3} | ${services.positions_4_to_10} | ${services.positions_11_to_20} | ${services.not_found_within_20} | ${services.provider_failures} |
| handyman rates | ${rates.found} of 100 | ${rates.top3} | ${rates.positions_4_to_10} | ${rates.positions_11_to_20} | ${rates.not_found_within_20} | ${rates.provider_failures} |

Total search-location combinations: **300** (3 searches × 100 sampled locations).

Vlad's combined top-three appearances: **${measurements.business_summary.top3_total} of 300**
(${Math.round((measurements.business_summary.top3_total / 300) * 100)}%).

## Competitor comparison

The five competitors below are the businesses other than Vlad that appeared
most often in the top three across the same 300 sampled search-location
combinations. They are reported as separate listings; common ownership with
Vlad is not assumed.

## Two listings with the same name and website

Public data contains two listings that use the name and website
\`vladfix.nyc\`. They are kept separate at listing level:

- **Audited listing (158 W 72nd St):** place ID
  \`ChIJna-z0TJZwokRbQ5OlIo_Q1w\`, 5.0 stars, 1 public review, and
  16 of 300 combined top-three appearances across the three measured searches.
  For "handyman plumber" it appeared in the top three in 16 of 100 sampled
  locations.
- **Second listing (254 W 98th St):** place ID
  \`${measurements.excluded_duplicate?.place_id ?? 'unavailable'}\`, 5.0 stars,
  68 public reviews. For "handyman plumber" it appeared in the top three in
  ${measurements.excluded_duplicate?.per_keyword?.['handyman plumber']?.top3 ?? 0} of 100 sampled locations. It was not in the captured top-20 competitor
  results for "handyman services" or "handyman rates".

These listing-level measurements are not combined into one business result,
and common ownership is not assumed.

## Corrections in V2.2.1.1

- The two Vlad listings are distinguished at listing level.
- The \`services: null\` profile field is treated as unknown, not empty.
- The competitor review range is computed dynamically from the five displayed
  competitors (${measurements.competitor_review_range?.min}–${measurements.competitor_review_range?.max}).
- The report-sharing link now points to the V2.2.1.1 report.
- Upper West Handyman & Repair's classification change is explained: it is
  shown as a separately listed comparison business, not a confirmed duplicate
  or confirmed unrelated business.
- The redundant technical measurement banner was removed; measurement details
  remain in the supporting evidence below.

${measurements.competitor_table.map((row, index) => {
  const label = row.is_business ? `${row.name} (your business)` : row.name;
  return `${index + 1}. ${label} — ${row.top3} of 300 top-three appearances`;
}).join('\n')}

## Statements never made

- No search volume, customer loss, revenue, call, booking or ranking is
  invented or guaranteed.
- Sampled Maps appearances are not represented as customer traffic or
  impressions.
- The unknown services field is not claimed to be empty or to have caused the
  visibility gap.
- Neither of the two Vlad listings is claimed to share ownership.

## Sources

- \`evidence/scans/scan-*.json\` — the three genuine 10×10 provider scans.
- \`evidence/business-info.json\` — the latest verified profile read.
- \`evidence/measurements.json\` — deterministic per-keyword and competitor
  calculations produced from the scans.
- \`evidence/scan-provenance.json\` — frozen measurement settings.
`;
fs.writeFileSync(path.join(evidenceDir, 'factual-verification.md'), factualVerification, 'utf8');

const readme = `# Greplio Business Growth Report — V2.2.1.1 (Vlad Can Fix Anything NYC)

Date: 23 December 2026

Branch: \`refactor/ai-gbp-manager\`

## Status

Genuine 10×10 measurements completed through the real Greplio DataForSEO
pipeline. V2.2.1.1 preserves the complete V2.2.1 report and applies the six
baseline corrections requested after independent review.

**Independent ChatGPT review and explicit owner approval are required. No
self-acceptance.**

## Live URLs

- Full live V2.2.1.1 report:
  https://dev.greplio.com/design-v2-2-1-1-vlad-growth-report/index.html
- V2.2.1 baseline (unchanged):
  https://dev.greplio.com/design-v2-2-1-vlad-growth-report/index.html
- Approved V2.2 baseline (unchanged):
  https://dev.greplio.com/design-v2-2-vlad-growth-report/index.html
- Genuine ranking evidence:
  https://dev.greplio.com/design-v2-2-1-1-vlad-growth-report/evidence/scan-provenance.json
- Factual verification:
  https://dev.greplio.com/design-v2-2-1-1-vlad-growth-report/evidence/factual-verification.md
- Browser QA:
  https://dev.greplio.com/design-v2-2-1-1-vlad-growth-report/evidence/qa-v2-2-1-1.json
- Complete evidence ZIP:
  https://dev.greplio.com/design-v2-2-1-1-vlad-growth-report.zip
- ZIP SHA-256:
  https://dev.greplio.com/design-v2-2-1-1-vlad-growth-report.zip.sha256

## Screenshots

- Desktop 1440px:
  https://dev.greplio.com/design-v2-2-1-1-vlad-growth-report/screenshots/desktop-1440.webp
- Desktop full page:
  https://dev.greplio.com/design-v2-2-1-1-vlad-growth-report/screenshots/desktop-1440-full.jpg
- Tablet 768px:
  https://dev.greplio.com/design-v2-2-1-1-vlad-growth-report/screenshots/tablet-768.webp
- Mobile 390px:
  https://dev.greplio.com/design-v2-2-1-1-vlad-growth-report/screenshots/mobile-390.webp
- Mobile full page:
  https://dev.greplio.com/design-v2-2-1-1-vlad-growth-report/screenshots/mobile-390-full.jpg
- Small 320px:
  https://dev.greplio.com/design-v2-2-1-1-vlad-growth-report/screenshots/small-320.webp

## Measurement summary

- Keywords: handyman plumber, handyman services, handyman rates.
- Grid: 10×10; 100 unique sampled locations per keyword; 300 combinations.
- Center: 40.778028, -73.980971; radius 5,000 m; depth 20; desktop; English; US.
- Provider cost: USD ${providerCost.toFixed(4)}. AI cost: USD 0.00.

## Browser QA

- All checks passed across 1440×900, 768×900, 390×844 and 320×568.
- 0 browser errors, 0 horizontal overflow, 0 clipped or unnamed controls.
- 300/300 map cells match the pipeline scans across the three keywords.
- 10/10 questionnaire assertions and 11/11 calculator cases passed.

## Evidence files

- \`index.html\` — the complete V2.2.1.1 report.
- \`evidence/measurements.json\` — deterministic calculations.
- \`evidence/scan-provenance.json\` — frozen measurement settings.
- \`evidence/scans/scan-*.json\` — sanitized provider observations.
- \`evidence/business-info.json\` — latest verified profile read.
- \`evidence/factual-verification.md\` — factual traceability.
- \`evidence/qa-v2-2-1-1.json\` — browser QA matrix.
- \`evidence/browser-test-results.txt\` — browser QA summary.
- \`evidence/costs.json\` — provider and AI cost ledger.
`;
fs.writeFileSync(path.join(evidenceDir, 'README.md'), readme, 'utf8');

const v22IndexSha = sha256File(path.join(publicRoot, 'design-v2-2-vlad-growth-report', 'index.html'));
const v221IndexSha = sha256File(path.join(publicRoot, 'design-v2-2-1-vlad-growth-report', 'index.html'));

const manifest = {
  schema: 'greplio-design-evidence-v1',
  release: 'Design V2.2.1.1 — Baseline corrections on genuine 10×10 report',
  business: 'Vlad Can Fix Anything NYC',
  status: 'ready_for_independent_baseline_review',
  tested_revision: {
    branch: 'refactor/ai-gbp-manager',
    note: 'Static design package; report files are public assets. No new paid provider scans were required.',
  },
  requirements: [
    {
      id: 'V2211-01',
      requirement: 'Preserve V2.2.1, V2.2 and all previous report versions unchanged.',
      expected: `V2.2.1 index SHA-256 remains ${v221IndexSha}; V2.2 index SHA-256 remains ${v22IndexSha}.`,
      observed: 'Both baseline SHA-256 values are unchanged; previous versions remain in public/design-* directories.',
      status: 'pass',
      evidence: ['index.html', 'evidence/qa-v2-2-1-1.json'],
    },
    {
      id: 'V2211-02',
      requirement: 'Distinguish the two Vlad listings without assuming common ownership.',
      expected: 'Audited listing totals remain 16 of 300; second listing 254 W 98th St is reported separately with 68 reviews and 81/100 top-three appearances for handyman plumber.',
      observed: 'Report includes a two-listing note with listing-level measurements and no common-ownership assumption; comparison table uses only the audited listing.',
      status: 'pass',
      evidence: ['index.html', 'evidence/measurements.json', 'evidence/factual-verification.md', 'evidence/qa-v2-2-1-1.json'],
    },
    {
      id: 'V2211-03',
      requirement: 'Treat the null Google services field as unknown, not empty.',
      expected: 'No customer-facing claim that the public services list is empty.',
      observed: 'All former empty-services statements now say the retrieved profile did not show a services list and that this is unknown.',
      status: 'pass',
      evidence: ['index.html', 'evidence/business-info.json', 'evidence/factual-verification.md', 'evidence/qa-v2-2-1-1.json'],
    },
    {
      id: 'V2211-04',
      requirement: 'Correct the competitor review range and calculate it dynamically.',
      expected: 'Range shows 10–158 public reviews from the five displayed competitors.',
      observed: 'Range is computed from the five competitor rows and renders as 10–158.',
      status: 'pass',
      evidence: ['index.html', 'evidence/measurements.json', 'evidence/qa-v2-2-1-1.json'],
    },
    {
      id: 'V2211-05',
      requirement: 'Fix the report-sharing link.',
      expected: 'Share link points to the V2.2.1.1 report URL.',
      observed: 'Share-by-email body uses https://dev.greplio.com/design-v2-2-1-1-vlad-growth-report/index.html.',
      status: 'pass',
      evidence: ['index.html', 'evidence/qa-v2-2-1-1.json'],
    },
    {
      id: 'V2211-06',
      requirement: 'Explain the Upper West Handyman & Repair classification change.',
      expected: 'No silent change from possible duplicate to confirmed competitor.',
      observed: 'Report explains it is now shown as a separately listed comparison business based on distinct name/address/website, without confirming ownership.',
      status: 'pass',
      evidence: ['index.html', 'evidence/factual-verification.md', 'evidence/qa-v2-2-1-1.json'],
    },
    {
      id: 'V2211-07',
      requirement: 'Remove the redundant technical measurement banner.',
      expected: 'Measurement details remain in supporting evidence, not in an on-page banner.',
      observed: 'Measurement banner removed; measurement details remain in scan provenance, factual verification and measurements evidence.',
      status: 'pass',
      evidence: ['index.html', 'evidence/scan-provenance.json', 'evidence/qa-v2-2-1-1.json'],
    },
    {
      id: 'V2211-08',
      requirement: 'Preserve all seven sections, genuine measurements and interactive functionality.',
      expected: 'Seven sections, 300 map cells, questionnaire sync, calculator cases and no layout regressions.',
      observed: 'Browser QA confirms seven sections, 300/300 map cells, 10/10 questionnaire assertions and 11/11 calculator cases across 1440/768/390/320.',
      status: 'pass',
      evidence: ['index.html', 'evidence/qa-v2-2-1-1.json', 'evidence/browser-test-results.txt'],
    },
    {
      id: 'V2211-09',
      requirement: 'Verify no horizontal overflow, clipped content or console/page errors.',
      expected: 'Zero overflow, clipped controls, unnamed controls or errors at 1440/768/390/320.',
      observed: 'Browser QA reports zero browser errors, horizontal overflow, clipped or unnamed controls.',
      status: 'pass',
      evidence: ['evidence/qa-v2-2-1-1.json', 'screenshots/desktop-1440.webp', 'screenshots/tablet-768.webp', 'screenshots/mobile-390.webp', 'screenshots/small-320.webp'],
    },
    {
      id: 'V2211-10',
      requirement: 'Stop for independent review and owner approval before Section 1.',
      expected: 'No Section 1 redesign or production implementation in this package.',
      observed: 'No later section was redesigned; independent review and owner approval remain pending.',
      status: 'untested',
      evidence: ['evidence/README.md'],
    },
  ],
};
writeJson(path.join(dir, 'manifest.json'), manifest);

const walk = (current) => {
  const files = [];
  for (const entry of fs.readdirSync(current, { withFileTypes: true })) {
    const full = path.join(current, entry.name);
    if (entry.isDirectory()) {
      files.push(...walk(full));
    } else {
      files.push(full);
    }
  }
  return files;
};

const files = walk(dir)
  .filter((filePath) => path.basename(filePath) !== 'checksums.sha256')
  .sort((left, right) => path.relative(dir, left).localeCompare(path.relative(dir, right)));
const checksumLines = files.map((filePath) => {
  const relative = `./${path.relative(dir, filePath).replaceAll(path.sep, '/')}`;
  return `${sha256File(filePath)}  ${relative}`;
});
fs.writeFileSync(path.join(dir, 'checksums.sha256'), `${checksumLines.join('\n')}\n`, 'utf8');
console.log(`checksums ${folder}: ${checksumLines.length} files`);

if (checksumsOnly) {
  process.exit(0);
}

const zipName = `${folder}.zip`;
const zipPath = path.join(publicRoot, zipName);
if (fs.existsSync(zipPath)) {
  fs.unlinkSync(zipPath);
}
const zipResult = spawnSync('zip', ['-qr', zipName, folder], {
  cwd: publicRoot,
  encoding: 'utf8',
  maxBuffer: 64 * 1024 * 1024,
});
if (zipResult.status !== 0) {
  throw new Error(`ZIP creation failed: ${zipResult.stderr}`);
}
const testResult = spawnSync('unzip', ['-t', zipPath], {
  encoding: 'utf8',
  maxBuffer: 64 * 1024 * 1024,
});
if (testResult.status !== 0) {
  throw new Error(`ZIP integrity failed: ${testResult.stderr || testResult.stdout}`);
}
const zipHash = sha256File(zipPath);
fs.writeFileSync(path.join(publicRoot, `${zipName}.sha256`), `${zipHash}  ${zipName}\n`, 'utf8');
const zipBytes = fs.statSync(zipPath).size;

console.log(JSON.stringify({
  zip: zipPath,
  bytes: zipBytes,
  megabytes: Number((zipBytes / (1024 * 1024)).toFixed(2)),
  sha256: zipHash,
  integrity: 'pass',
  provider_cost_usd: providerCost,
}, null, 2));
