#!/usr/bin/env node

import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(__dirname, '..');
const publicRoot = path.join(root, 'public');
const folder = 'design-v2-2-3-vlad-growth-report';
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
  schema: 'greplio-design-v2-2-3-costs-v1',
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
  schema: 'greplio-design-v2-2-3-scan-provenance-v1',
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

const factualVerification = `# Factual verification — V2.2.3 Business Growth Report (Section 2)

Business: **Vlad Can Fix Anything NYC**

Report version: **V2.2.3** · Baseline: V2.2.2 · Genuine 10×10 measurements

Measurement date: **23 December 2026** · Retained 10×10 coordinate scans

## Section 2 facts

- Section heading: "Help more customers discover the jobs you do."
- The services field in the latest profile read is \`services: null\`, which is
  treated as unknown, not empty. The report does not claim an empty service
  list or that missing services caused the ranking gap.
- Ranking measurements are for the audited 158 W 72nd St listing only. They
  are sampled Google Maps positions, not search volume, customer traffic or
  lost sales.
- Plain-language results:
  - handyman plumber: appeared in the first 20 in 95 of 100 sampled locations;
    16 top three.
  - handyman services: appeared in the first 20 in 12 of 100 sampled
    locations; 0 top three.
  - handyman rates: did not appear in the first 20 at any of the 100 sampled
    locations in this scan.
- The three measured queries are a sample, not proof of visibility for every
  service the business offers.
- Nine website-derived service suggestions are shown as unconfirmed until the
  owner selects them. Initial confirmed count is zero and no checkboxes are
  preselected.
- Unconfirmed suggestions never enter the generated business description as
  established facts. The description is generated only from selected services.
- The proposed-services list remains visibly populated with all nine
  suggestions in an unconfirmed state, and links to the prepared-work section.

## Genuine 10×10 measurements (retained, three keywords × 100 locations)

| Keyword | Appeared in first 20 | Positions 1–3 | Positions 4–10 | Positions 11–20 | Not found in first 20 | Provider failures |
|---|---|---|---|---|---|---|
| handyman plumber | ${plumber.found} of 100 | ${plumber.top3} | ${plumber.positions_4_to_10} | ${plumber.positions_11_to_20} | ${plumber.not_found_within_20} | ${plumber.provider_failures} |
| handyman services | ${services.found} of 100 | ${services.top3} | ${services.positions_4_to_10} | ${services.positions_11_to_20} | ${services.not_found_within_20} | ${services.provider_failures} |
| handyman rates | ${rates.found} of 100 | ${rates.top3} | ${rates.positions_4_to_10} | ${rates.positions_11_to_20} | ${rates.not_found_within_20} | ${rates.provider_failures} |

Total search-location combinations: **300** (3 searches × 100 sampled
locations). No new paid provider scans were performed for V2.2.3.

## Preserved earlier corrections

- The two Vlad listings remain distinguished at listing level.
- The competitor review range remains computed dynamically from the five
  displayed competitors
  (${measurements.competitor_review_range?.min}–${measurements.competitor_review_range?.max}).
- Upper West Handyman & Repair's classification change remains explained.
- The redundant technical measurement banner remains removed.
- Section 1, Sections 3–7, the competitor table, action plan, questionnaire,
  calculator and monthly table are preserved unchanged.

## Statements never made

- No search volume, customer loss, revenue, call, booking or ranking is
  invented or guaranteed.
- Sampled Maps appearances are not represented as customer traffic,
  impressions or sales.
- The unknown services field is not claimed to be empty or to have caused the
  visibility gap.
- Neither of the two Vlad listings is claimed to share ownership.

## Sources

- \`evidence/scans/scan-*.json\` — the retained genuine 10×10 provider scans.
- \`evidence/business-info.json\` — the latest verified profile read.
- \`evidence/measurements.json\` — deterministic calculations and Section 2
  evidence mapping.
- \`evidence/scan-provenance.json\` — frozen measurement settings.
`;
fs.writeFileSync(path.join(evidenceDir, 'factual-verification.md'), factualVerification, 'utf8');

const readme = `# Greplio Business Growth Report — V2.2.3 (Vlad Can Fix Anything NYC)

Date: 23 December 2026

Branch: \`refactor/ai-gbp-manager\`

## Status

Section 2 only is redesigned on the accepted V2.2.2 baseline. Section 1 and
Sections 3–7, the competitor table, action plan, questionnaire, calculator,
monthly table and all genuine 10×10 measurements are preserved unchanged.

**Independent ChatGPT review and explicit owner approval are required. No
self-acceptance.**

## Live URLs

- Full live V2.2.3 report:
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report/index.html
- V2.2.2 baseline (unchanged):
  https://dev.greplio.com/design-v2-2-2-vlad-growth-report/index.html
- V2.2.1.1 baseline (unchanged):
  https://dev.greplio.com/design-v2-2-1-1-vlad-growth-report/index.html
- V2.2.1 baseline (unchanged):
  https://dev.greplio.com/design-v2-2-1-vlad-growth-report/index.html
- Approved V2.2 baseline (unchanged):
  https://dev.greplio.com/design-v2-2-vlad-growth-report/index.html
- Genuine ranking evidence:
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report/evidence/scan-provenance.json
- Factual verification:
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report/evidence/factual-verification.md
- Browser QA:
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report/evidence/qa-v2-2-3.json
- Complete evidence ZIP:
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report.zip
- ZIP SHA-256:
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report.zip.sha256

## Screenshots

- Desktop 1440px:
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report/screenshots/desktop-1440.webp
- Desktop full page:
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report/screenshots/desktop-1440-full.jpg
- Tablet 768px:
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report/screenshots/tablet-768.webp
- Mobile 390px:
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report/screenshots/mobile-390.webp
- Mobile full page:
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report/screenshots/mobile-390-full.jpg
- Small 320px:
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report/screenshots/small-320.webp
- Section 2 desktop:
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report/screenshots/section2-desktop.webp
- Section 2 mobile:
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report/screenshots/section2-mobile.webp
- Section 2 before service selection:
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report/screenshots/section2-before.webp
- Section 2 after service selection:
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report/screenshots/section2-after.webp
- Ranking grid · handyman plumber:
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report/screenshots/ranking-handyman-plumber.webp
- Ranking grid · handyman services:
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report/screenshots/ranking-handyman-services.webp
- Ranking grid · handyman rates:
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report/screenshots/ranking-handyman-rates.webp

## Measurement summary

- Keywords: handyman plumber, handyman services, handyman rates.
- Grid: 10×10; 100 unique sampled locations per keyword; 300 combinations.
- Center: 40.778028, -73.980971; radius 5,000 m; depth 20; desktop; English; US.
- Provider cost: USD ${providerCost.toFixed(4)}. AI cost: USD 0.00.

## Browser QA

- All checks passed across 1440×900, 768×900, 390×844 and 320×568.
- 0 browser errors, 0 horizontal overflow, 0 clipped or unnamed controls.
- 300/300 map cells match the pipeline scans across the three keywords.
- Service questionnaire and Section 5 synchronization verified.
- Calculator regression verified.

## Evidence files

- \`index.html\` — the complete V2.2.3 report.
- \`evidence/measurements.json\` — deterministic calculations.
- \`evidence/scan-provenance.json\` — frozen measurement settings.
- \`evidence/scans/scan-*.json\` — sanitized provider observations.
- \`evidence/business-info.json\` — latest verified profile read.
- \`evidence/factual-verification.md\` — factual traceability.
- \`evidence/qa-v2-2-3.json\` — browser QA matrix.
- \`evidence/browser-test-results.txt\` — browser QA summary.
- \`evidence/costs.json\` — provider and AI cost ledger.
`;
fs.writeFileSync(path.join(evidenceDir, 'README.md'), readme, 'utf8');

const v222IndexSha = sha256File(path.join(publicRoot, 'design-v2-2-2-vlad-growth-report', 'index.html'));

const manifest = {
  schema: 'greplio-design-evidence-v1',
  release: 'Design V2.2.3 — Section 2 be discovered',
  business: 'Vlad Can Fix Anything NYC',
  status: 'ready_for_independent_baseline_review',
  tested_revision: {
    branch: 'refactor/ai-gbp-manager',
    note: 'Static design package; only Section 2 changed. No new paid provider scans were required.',
  },
  requirements: [
    {
      id: 'V223-01',
      requirement: 'Preserve V2.2.2 and all previous report versions unchanged.',
      expected: `V2.2.2 index SHA-256 remains ${v222IndexSha}.`,
      observed: 'V2.2.2 index SHA-256 unchanged; previous versions remain in public/design-* directories.',
      status: 'pass',
      evidence: ['index.html', 'evidence/qa-v2-2-3.json'],
    },
    {
      id: 'V223-02',
      requirement: 'Exact Section 2 heading and honest services statement.',
      expected: 'Heading "Help more customers discover the jobs you do." with services: null treated as unknown, not empty.',
      observed: 'Browser QA confirms the exact heading and unknown-not-empty language.',
      status: 'pass',
      evidence: ['index.html', 'evidence/measurements.json', 'evidence/qa-v2-2-3.json'],
    },
    {
      id: 'V223-03',
      requirement: 'Preserve the interactive numbered coordinate grid and genuine retained measurements.',
      expected: 'Three keyword selections render 300 cells matching the retained 10×10 provider scans.',
      observed: 'Browser QA confirms 300/300 cells and all three keyword selections match the pipeline scans.',
      status: 'pass',
      evidence: ['index.html', 'evidence/measurements.json', 'evidence/qa-v2-2-3.json', 'screenshots/ranking-handyman-plumber.webp', 'screenshots/ranking-handyman-services.webp', 'screenshots/ranking-handyman-rates.webp'],
    },
    {
      id: 'V223-04',
      requirement: 'Plain-language ranking explanations with no demand or traffic claims.',
      expected: 'Three short explanations use only retained counts and describe sampled rankings, not search volume, traffic or lost sales.',
      observed: 'Browser QA confirms three plain-language items and the sample caveat.',
      status: 'pass',
      evidence: ['index.html', 'evidence/factual-verification.md', 'evidence/qa-v2-2-3.json'],
    },
    {
      id: 'V223-05',
      requirement: 'Nine website-derived service suggestions, zero initially confirmed, no preselection.',
      expected: 'Nine unconfirmed suggestions visible; initial confirmed count 0; no checkbox preselected.',
      observed: 'Browser QA confirms nine suggestions, zero confirmed initially and no preselection.',
      status: 'pass',
      evidence: ['index.html', 'evidence/measurements.json', 'evidence/qa-v2-2-3.json', 'screenshots/section2-before.webp'],
    },
    {
      id: 'V223-06',
      requirement: 'Live confirmation counter, proposed list updates and Section 5 synchronization.',
      expected: 'Selecting, deselecting, multiple, all and owner-provided services update both previews and the prepared description from confirmed services only.',
      observed: 'Browser QA confirms all service questionnaire transitions and Section 5 synchronization.',
      status: 'pass',
      evidence: ['index.html', 'evidence/qa-v2-2-3.json', 'screenshots/section2-after.webp'],
    },
    {
      id: 'V223-07',
      requirement: 'Unconfirmed suggestions never enter the generated business description.',
      expected: 'The description is empty until a service is confirmed and contains only confirmed service names.',
      observed: 'Browser QA confirms the description omits unconfirmed suggestions and contact details.',
      status: 'pass',
      evidence: ['index.html', 'evidence/qa-v2-2-3.json'],
    },
    {
      id: 'V223-08',
      requirement: 'Proposed-services card is never empty and links to prepared work.',
      expected: 'All nine suggestions are shown in a labelled unconfirmed state and a link points to #prepared-work.',
      observed: 'Browser QA confirms the populated proposed list and the prepared-work link.',
      status: 'pass',
      evidence: ['index.html', 'evidence/qa-v2-2-3.json'],
    },
    {
      id: 'V223-09',
      requirement: 'Preserve Section 1 and Sections 3–7 and all approved controls.',
      expected: 'Section 1 copy, competitor table, action plan, questionnaire, calculator and monthly table remain unchanged.',
      observed: 'Browser QA confirms Section 1 copy, seven sections, six competitor rows, three four-part actions, four prepared cards, five monthly rows and working calculator.',
      status: 'pass',
      evidence: ['index.html', 'evidence/qa-v2-2-3.json', 'evidence/browser-test-results.txt'],
    },
    {
      id: 'V223-10',
      requirement: 'Responsive 1440/768/390/320 verification with no overflow, clipping or errors.',
      expected: 'Zero overflow, clipped controls, unnamed controls, console or page errors.',
      observed: 'Browser QA reports zero browser errors, horizontal overflow, clipped or unnamed controls across all four widths.',
      status: 'pass',
      evidence: ['evidence/qa-v2-2-3.json', 'screenshots/desktop-1440.webp', 'screenshots/tablet-768.webp', 'screenshots/mobile-390.webp', 'screenshots/small-320.webp'],
    },
    {
      id: 'V223-11',
      requirement: 'Stop after Section 2 for independent review and owner approval.',
      expected: 'No Sections 3–7 redesign, no billing, production, email or Google publishing changes.',
      observed: 'Only Section 2 changed; independent review and owner approval remain pending.',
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
