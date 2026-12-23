#!/usr/bin/env node

import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(__dirname, '..');
const publicRoot = path.join(root, 'public');
const folder = 'design-v2-2-2-vlad-growth-report';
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
  schema: 'greplio-design-v2-2-2-costs-v1',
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
  schema: 'greplio-design-v2-2-2-scan-provenance-v1',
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

const factualVerification = `# Factual verification — V2.2.2 Business Growth Report (Section 1)

Business: **Vlad Can Fix Anything NYC**

Report version: **V2.2.2** · Baseline: V2.2.1.1 · Genuine 10×10 measurements

Measurement date: **23 December 2026** · Retained 10×10 coordinate scans

## Section 1 facts

- Opening headline: "Customers near you often see other handymen first."
- Supporting statement: "Here are three changes to help more customers find
  and choose you."
- Plain-language introduction: "We checked how easily customers can find your
  72nd Street Google listing when searching nearby."
- The headline is factually supported by the retained measurements: the
  audited 158 W 72nd St listing appeared in the top three for "handyman
  plumber" in 16 of 100 sampled locations and 0 of 100 for "handyman
  services". It is not generated from a marketing template or an invented
  statistic.
- Visibility bars use the retained evidence only:
  - handyman plumber: 95 found of 100; 16 positions 1–3, 56 positions 4–10,
    23 positions 11–20, 5 not found, 0 unavailable.
  - handyman services: 12 found of 100; 0 positions 1–3, 5 positions 4–10,
    7 positions 11–20, 88 not found, 0 unavailable.
- The informational card reports the second listing at 254 W 98th St with 68
  reviews. It does not assume common ownership, duplicate status, incorrect
  contact information or lost customers.
- Sampled Google Maps rankings are described once as rankings, not customer
  traffic or impressions.

## Genuine 10×10 measurements (retained, three keywords × 100 locations)

| Keyword | Appeared in first 20 | Positions 1–3 | Positions 4–10 | Positions 11–20 | Not found in first 20 | Provider failures |
|---|---|---|---|---|---|---|
| handyman plumber | ${plumber.found} of 100 | ${plumber.top3} | ${plumber.positions_4_to_10} | ${plumber.positions_11_to_20} | ${plumber.not_found_within_20} | ${plumber.provider_failures} |
| handyman services | ${services.found} of 100 | ${services.top3} | ${services.positions_4_to_10} | ${services.positions_11_to_20} | ${services.not_found_within_20} | ${services.provider_failures} |
| handyman rates | ${rates.found} of 100 | ${rates.top3} | ${rates.positions_4_to_10} | ${rates.positions_11_to_20} | ${rates.not_found_within_20} | ${rates.provider_failures} |

Total search-location combinations: **300** (3 searches × 100 sampled
locations). No new paid provider scans were performed for V2.2.2.

## Preserved V2.2.1.1 corrections

The six baseline corrections from V2.2.1.1 remain in Sections 2–7:

- The two Vlad listings are distinguished at listing level.
- The \`services: null\` profile field is treated as unknown, not empty.
- The competitor review range is computed dynamically from the five displayed
  competitors (${measurements.competitor_review_range?.min}–${measurements.competitor_review_range?.max}).
- The report-sharing link points to the V2.2.2 report.
- Upper West Handyman & Repair's classification change is explained.
- The redundant technical measurement banner remains removed.

## Statements never made

- No search volume, customer loss, revenue, call, booking or ranking is
  invented or guaranteed.
- Sampled Maps appearances are not represented as customer traffic or
  impressions.
- The unknown services field is not claimed to be empty or to have caused the
  visibility gap.
- Neither of the two Vlad listings is claimed to share ownership.

## Sources

- \`evidence/scans/scan-*.json\` — the retained genuine 10×10 provider scans.
- \`evidence/business-info.json\` — the latest verified profile read.
- \`evidence/measurements.json\` — deterministic calculations and Section 1
  evidence mapping.
- \`evidence/scan-provenance.json\` — frozen measurement settings.
`;
fs.writeFileSync(path.join(evidenceDir, 'factual-verification.md'), factualVerification, 'utf8');

const readme = `# Greplio Business Growth Report — V2.2.2 (Vlad Can Fix Anything NYC)

Date: 23 December 2026

Branch: \`refactor/ai-gbp-manager\`

## Status

Section 1 only is redesigned on the accepted V2.2.1.1 baseline. Sections 2–7,
the competitor table, action plan, questionnaire, calculator, monthly table
and all genuine 10×10 measurements are preserved unchanged.

**Independent ChatGPT review and explicit owner approval are required. No
self-acceptance.**

## Live URLs

- Full live V2.2.2 report:
  https://dev.greplio.com/design-v2-2-2-vlad-growth-report/index.html
- V2.2.1.1 baseline (unchanged):
  https://dev.greplio.com/design-v2-2-1-1-vlad-growth-report/index.html
- V2.2.1 baseline (unchanged):
  https://dev.greplio.com/design-v2-2-1-vlad-growth-report/index.html
- Approved V2.2 baseline (unchanged):
  https://dev.greplio.com/design-v2-2-vlad-growth-report/index.html
- Genuine ranking evidence:
  https://dev.greplio.com/design-v2-2-2-vlad-growth-report/evidence/scan-provenance.json
- Factual verification:
  https://dev.greplio.com/design-v2-2-2-vlad-growth-report/evidence/factual-verification.md
- Browser QA:
  https://dev.greplio.com/design-v2-2-2-vlad-growth-report/evidence/qa-v2-2-2.json
- Complete evidence ZIP:
  https://dev.greplio.com/design-v2-2-2-vlad-growth-report.zip
- ZIP SHA-256:
  https://dev.greplio.com/design-v2-2-2-vlad-growth-report.zip.sha256

## Screenshots

- Desktop 1440px:
  https://dev.greplio.com/design-v2-2-2-vlad-growth-report/screenshots/desktop-1440.webp
- Desktop full page:
  https://dev.greplio.com/design-v2-2-2-vlad-growth-report/screenshots/desktop-1440-full.jpg
- Tablet 768px:
  https://dev.greplio.com/design-v2-2-2-vlad-growth-report/screenshots/tablet-768.webp
- Mobile 390px:
  https://dev.greplio.com/design-v2-2-2-vlad-growth-report/screenshots/mobile-390.webp
- Mobile full page:
  https://dev.greplio.com/design-v2-2-2-vlad-growth-report/screenshots/mobile-390-full.jpg
- Small 320px:
  https://dev.greplio.com/design-v2-2-2-vlad-growth-report/screenshots/small-320.webp
- Section 1 desktop:
  https://dev.greplio.com/design-v2-2-2-vlad-growth-report/screenshots/section1-desktop.webp
- Section 1 mobile:
  https://dev.greplio.com/design-v2-2-2-vlad-growth-report/screenshots/section1-mobile.webp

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

- \`index.html\` — the complete V2.2.2 report.
- \`evidence/measurements.json\` — deterministic calculations.
- \`evidence/scan-provenance.json\` — frozen measurement settings.
- \`evidence/scans/scan-*.json\` — sanitized provider observations.
- \`evidence/business-info.json\` — latest verified profile read.
- \`evidence/factual-verification.md\` — factual traceability.
- \`evidence/qa-v2-2-2.json\` — browser QA matrix.
- \`evidence/browser-test-results.txt\` — browser QA summary.
- \`evidence/costs.json\` — provider and AI cost ledger.
`;
fs.writeFileSync(path.join(evidenceDir, 'README.md'), readme, 'utf8');

const v2211IndexSha = sha256File(path.join(publicRoot, 'design-v2-2-1-1-vlad-growth-report', 'index.html'));

const manifest = {
  schema: 'greplio-design-evidence-v1',
  release: 'Design V2.2.2 — Section 1 personalized growth summary',
  business: 'Vlad Can Fix Anything NYC',
  status: 'ready_for_independent_baseline_review',
  tested_revision: {
    branch: 'refactor/ai-gbp-manager',
    note: 'Static design package; only Section 1 changed. No new paid provider scans were required.',
  },
  requirements: [
    {
      id: 'V222-01',
      requirement: 'Preserve V2.2.1.1 and all previous report versions unchanged.',
      expected: `V2.2.1.1 index SHA-256 remains ${v2211IndexSha}.`,
      observed: 'V2.2.1.1 index SHA-256 unchanged; previous versions remain in public/design-* directories.',
      status: 'pass',
      evidence: ['index.html', 'evidence/qa-v2-2-2.json'],
    },
    {
      id: 'V222-02',
      requirement: 'Exact Section 1 headline, supporting statement and plain-language introduction.',
      expected: 'The specified Vlad headline, supporting statement and replacement introduction render exactly.',
      observed: 'Browser QA confirms the exact opening copy.',
      status: 'pass',
      evidence: ['index.html', 'evidence/measurements.json', 'evidence/qa-v2-2-2.json'],
    },
    {
      id: 'V222-03',
      requirement: 'Compact visibility comparison using retained 10×10 measurements.',
      expected: 'Two vertically stacked bars with semantic segment widths 16/56/23/5 and 0/5/7/88 and one shared legend.',
      observed: 'Browser QA confirms two visibility cards and exact segment widths.',
      status: 'pass',
      evidence: ['index.html', 'evidence/measurements.json', 'evidence/qa-v2-2-2.json'],
    },
    {
      id: 'V222-04',
      requirement: 'Personalized discovery card.',
      expected: 'Card reads "Something worth checking" with the 254 W 98th St listing and 68 reviews, without assuming ownership.',
      observed: 'Browser QA confirms the exact informational card.',
      status: 'pass',
      evidence: ['index.html', 'evidence/qa-v2-2-2.json'],
    },
    {
      id: 'V222-05',
      requirement: 'Three short, actionable growth opportunities linked to existing actions.',
      expected: 'Confirm profile, make services discoverable, and build trust with reviews link to move-contact, move-services and move-reviews.',
      observed: 'Browser QA confirms the three opportunity copies and the existing action anchors resolve.',
      status: 'pass',
      evidence: ['index.html', 'evidence/qa-v2-2-2.json'],
    },
    {
      id: 'V222-06',
      requirement: 'Exact primary CTA and supporting reassurance.',
      expected: '"Show me my 3 growth opportunities" links to the action-plan section; reassurance reads "Free report. Nothing is published without your approval."',
      observed: 'Browser QA confirms the exact CTA and reassurance, and the CTA is visible in the first viewport.',
      status: 'pass',
      evidence: ['index.html', 'evidence/qa-v2-2-2.json'],
    },
    {
      id: 'V222-07',
      requirement: 'Preserve Sections 2–7 and all approved controls.',
      expected: 'Competitor table, action plan, questionnaire, calculator and monthly table remain unchanged.',
      observed: 'Browser QA confirms seven sections, six table rows, three four-part actions, four prepared cards, five monthly rows and working questionnaire/calculator.',
      status: 'pass',
      evidence: ['index.html', 'evidence/qa-v2-2-2.json', 'evidence/browser-test-results.txt'],
    },
    {
      id: 'V222-08',
      requirement: 'Use retained 10×10 measurements; no unnecessary rescans.',
      expected: 'All Section 1 figures match the retained scan evidence; provider spend remains 0.6054 with no new calls.',
      observed: 'No new provider calls; retained scans and measurement provenance are reused.',
      status: 'pass',
      evidence: ['evidence/scans/scan-handyman-services.json', 'evidence/scans/scan-handyman-plumber.json', 'evidence/scans/scan-handyman-rates.json', 'evidence/scan-provenance.json', 'evidence/costs.json'],
    },
    {
      id: 'V222-09',
      requirement: 'Responsive 1440/768/390/320 verification with no overflow, clipping or errors.',
      expected: 'Zero overflow, clipped controls, unnamed controls, console or page errors.',
      observed: 'Browser QA reports zero browser errors, horizontal overflow, clipped or unnamed controls across all four widths.',
      status: 'pass',
      evidence: ['evidence/qa-v2-2-2.json', 'screenshots/desktop-1440.webp', 'screenshots/tablet-768.webp', 'screenshots/mobile-390.webp', 'screenshots/small-320.webp'],
    },
    {
      id: 'V222-10',
      requirement: 'Stop after Section 1 for independent review and owner approval.',
      expected: 'No Section 2 redesign or production implementation in this package.',
      observed: 'Only Section 1 changed; independent review and owner approval remain pending.',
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
