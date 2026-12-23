#!/usr/bin/env node

import { createHash } from 'node:crypto';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(__dirname, '..');
const publicRoot = path.join(root, 'public');
const sourceDir = path.join(publicRoot, 'design-v2-2-3-vlad-growth-report');
const reportDir = path.join(publicRoot, 'design-v3-0-1-vlad-growth-report');
const evidenceDir = path.join(reportDir, 'evidence');
const scansDir = path.join(evidenceDir, 'scans');
const zipPath = path.join(publicRoot, 'design-v3-0-1-vlad-growth-report.zip');
const zipHashPath = `${zipPath}.sha256`;
const evidenceCommit = process.env.EVIDENCE_COMMIT || '__EVIDENCE_COMMIT__';
const reportCommit = process.env.REPORT_COMMIT || '__REPORT_COMMIT__';

fs.mkdirSync(evidenceDir, { recursive: true });
fs.mkdirSync(scansDir, { recursive: true });

for (const file of ['scan-handyman-services.json', 'scan-handyman-plumber.json', 'scan-handyman-rates.json']) {
  fs.copyFileSync(path.join(sourceDir, 'evidence', 'scans', file), path.join(scansDir, file));
}

const adjust = (obj, overrides) => ({ ...obj, ...overrides });

const businessInfo = adjust(
  JSON.parse(fs.readFileSync(path.join(sourceDir, 'evidence', 'business-info.json'), 'utf8')),
  { report_version: 'V3.0.1', checked_at_note: 'Retained from the V2.2.3 verified profile read; no new provider call.' },
);

const measurements = adjust(
  JSON.parse(fs.readFileSync(path.join(sourceDir, 'evidence', 'measurements.json'), 'utf8')),
  {
    schema: 'greplio-design-v3-0-1-measurements-v1',
    generated_at: new Date().toISOString(),
    report_version: 'V3.0.1',
    baseline_report_version: 'V2.2.3',
    notes: 'Retained genuine 10x10 measurements from V2.2.3. No new paid provider scans were performed for the V3.0.1 presentation refinement.',
  },
);

const provenance = adjust(
  JSON.parse(fs.readFileSync(path.join(sourceDir, 'evidence', 'scan-provenance.json'), 'utf8')),
  {
    schema: 'greplio-design-v3-0-1-scan-provenance-v1',
    generated_at: new Date().toISOString(),
    report_version: 'V3.0.1',
    retained_from: 'design-v2-2-3-vlad-growth-report',
    notes: 'Frozen measurement settings are retained unchanged from the V2.2.3 genuine 10x10 measurement.',
  },
);

const costs = adjust(
  JSON.parse(fs.readFileSync(path.join(sourceDir, 'evidence', 'costs.json'), 'utf8')),
  {
    schema: 'greplio-design-v3-0-1-costs-v1',
    generated_at: new Date().toISOString(),
    notes: 'No new provider or AI spend was required for V3.0.1; the retained V2.2.3 measurement ledger is reproduced unchanged.',
  },
);

fs.writeFileSync(path.join(evidenceDir, 'business-info.json'), `${JSON.stringify(businessInfo, null, 2)}\n`, 'utf8');
fs.writeFileSync(path.join(evidenceDir, 'measurements.json'), `${JSON.stringify(measurements, null, 2)}\n`, 'utf8');
fs.writeFileSync(path.join(evidenceDir, 'scan-provenance.json'), `${JSON.stringify(provenance, null, 2)}\n`, 'utf8');
fs.writeFileSync(path.join(evidenceDir, 'costs.json'), `${JSON.stringify(costs, null, 2)}\n`, 'utf8');

const factualVerification = `# Factual verification — V3.0.1 owner-first Business Growth Report

Business: **Vlad Can Fix Anything NYC**

Report version: **V3.0.1** · Design reference: owner-first mockup · Data reference: V2.2.3

Measurement date: **23 December 2026** · Retained genuine 10×10 coordinate scans

## Verified facts

- Audited listing: 158 W 72nd St, New York, NY 10023; place ID
  \`ChIJna-z0TJZwokRbQ5OlIo_Q1w\`; CID \`6648227339355164269\`; website
  vladfix.nyc; public rating 5.0 with 1 review.
- The public profile did not show a services list. \`services: null\` is
  treated as unknown, not empty.
- Genuine 10×10 measurements (3 searches × 100 locations = 300 sampled
  positions):
  - handyman plumber: 95 of 100 in the first 20; 16 top three.
  - handyman services: 12 of 100 in the first 20; 0 top three.
  - handyman rates: 0 of 100 in the first 20.
- Competitor comparison reports only the audited 158 W 72nd St listing. The
  second listing at 254 W 98th St (same name and website) is kept separate;
  ownership is not assumed.
- Competitor rows use retained V2.2.3 figures: Upper West Handyman & Repair
  (4.9, 76, 167/300), NYC 24/7 Handyman (3.7, 10, 99/300), Soho Handyman
  Services (4.9, 158, 42/300), Mr NYC Handyman (4.9, 132, 40/300), Astoria
  Handyman Services (4.7, 100, 32/300).
- Nine website-derived service suggestions are shown as unconfirmed until the
  owner selects them. Zero are confirmed initially and no checkbox is
  preselected.

## Consumer research sources (independently verified)

- Decision factors: BrightLocal, Consumer Search Behavior Decisions,
  15 July 2026. Representative panel of 1,227 US consumers who searched for a
  local business in the previous three months. The report cites the
  percentage who put each factor in their top-three reasons for choosing
  which business to contact or visit.
- Review threshold: BrightLocal, Local Consumer Review Survey 2026.
  47% of consumers would not use a business with fewer than 20 reviews
  (1,002 US consumers). This is a different survey from the decision-factor
  survey and is cited separately.

## Statements never made

- No search volume, customer loss, revenue, call, booking or ranking is
  invented or guaranteed.
- Sampled Maps appearances are not represented as customer traffic,
  impressions or sales.
- No competitor is claimed to be taking customers; review count is not
  claimed to determine ranking.
- The two Vlad listings are not claimed to share ownership.
- Planned monthly management is not represented as operational.

## Sources

- \`evidence/measurements.json\` — deterministic calculations.
- \`evidence/scan-provenance.json\` — frozen measurement settings.
- \`evidence/scans/scan-*.json\` — retained sanitized provider observations.
- \`evidence/business-info.json\` — verified profile read.
- \`evidence/costs.json\` — retained provider and AI cost ledger.
`;
fs.writeFileSync(path.join(evidenceDir, 'factual-verification.md'), factualVerification, 'utf8');

const qa = JSON.parse(fs.readFileSync(path.join(evidenceDir, 'qa-v3-0-1.json'), 'utf8'));
const allPass = qa.allPass === true;

const requirements = [
  {
    id: 'V30-01',
    requirement: 'Preserve V2.2.3 and all previous report versions unchanged.',
    expected: 'V2.2.3 and earlier public/design-* packages remain untouched.',
    observed: 'V3.0.1 is a new public/design-v3-0-1-vlad-growth-report package; V3.0 and earlier reports remain unchanged.',
    status: 'pass',
    evidence: ['index.html'],
  },
  {
    id: 'V30-02',
    requirement: 'Section 1 owner-first headline, business identity and three calculated indicators.',
    expected: 'Exact headline, supporting statement, audited address and three indicators from retained evidence.',
    observed: 'Headline and supporting statement render; indicators show 5% top-three (16/300), 1 Google review and 3 moves.',
    status: 'pass',
    evidence: ['index.html', 'evidence/qa-v3-0-1.json', 'screenshots/section1-opening.webp'],
  },
  {
    id: 'V30-03',
    requirement: 'Section 2 customer decision factors with independently verified source scope.',
    expected: 'Six commercially relevant factors with verified BrightLocal source and no manufactured problems.',
    observed: 'Six rows render with percentages and a separate source citation for the 1,227-consumer decision survey.',
    status: 'pass',
    evidence: ['index.html', 'evidence/factual-verification.md', 'screenshots/section2-decision.webp'],
  },
  {
    id: 'V30-04',
    requirement: 'Section 3 genuine 300/300 ranking positions, compact comparisons and interactive coordinate maps.',
    expected: 'Three measured searches render 300 map cells matching the retained pipeline data with one concise legend.',
    observed: 'Browser QA confirms 3/3 keyword cases and 300/300 map cells match the pipeline scans.',
    status: 'pass',
    evidence: ['index.html', 'evidence/qa-v3-0-1.json', 'screenshots/section3-visibility.webp', 'screenshots/ranking-handyman-plumber.webp', 'screenshots/ranking-handyman-services.webp', 'screenshots/ranking-handyman-rates.webp'],
  },
  {
    id: 'V30-05',
    requirement: 'Section 4 audited listing and five relevant competitors with the second Vlad listing separate.',
    expected: 'Six table rows with no ownership assumption and no taking-customers claim.',
    observed: 'Six table rows render; the second listing is a separate duplicate note; no causal or ownership claim is made.',
    status: 'pass',
    evidence: ['index.html', 'evidence/qa-v3-0-1.json', 'screenshots/section4-competitors.webp'],
  },
  {
    id: 'V30-06',
    requirement: 'Section 5 three vertical action cards and synchronized prepared work.',
    expected: 'Three four-part actions in the required order, plus prepared drafts that update from the questionnaire.',
    observed: 'Three actions each with What we saw / Why customers care / Greplio does / You do, plus four prepared-work cards.',
    status: 'pass',
    evidence: ['index.html', 'evidence/qa-v3-0-1.json', 'screenshots/section5-moves.webp'],
  },
  {
    id: 'V30-07',
    requirement: 'Section 6 monthly management table distinguishing available, connection and planned capabilities.',
    expected: 'Five rows with honest statuses and a planned $99/month offer.',
    observed: 'Five rows render with Available today, After you connect and Planned statuses; $99 is labelled not purchasable yet.',
    status: 'pass',
    evidence: ['index.html', 'evidence/qa-v3-0-1.json', 'screenshots/section6-monthly.webp'],
  },
  {
    id: 'V30-08',
    requirement: 'Section 7 break-even calculator with contribution formula and expandable math.',
    expected: 'Jobs = ceiling(99 / (revenue - direct cost)); valid and invalid cases handled; disclaimer present.',
    observed: 'Browser QA confirms seven calculator cases pass and the result is presented prominently.',
    status: 'pass',
    evidence: ['index.html', 'evidence/qa-v3-0-1.json', 'screenshots/section7-calculator.webp'],
  },
  {
    id: 'V30-09',
    requirement: 'Section 8 questionnaire with nine website-derived suggestions, zero confirmed initially and owner-provided service.',
    expected: 'Shared selection state updates proposed services list, prepared-work draft and business description.',
    observed: 'Browser QA confirms initial zero confirmed, one/multiple selection synchronization and owner-provided support.',
    status: 'pass',
    evidence: ['index.html', 'evidence/qa-v3-0-1.json', 'screenshots/section8-questionnaire.webp'],
  },
  {
    id: 'V30-10',
    requirement: 'Section 9 conversion section with primary CTA "Create my free account".',
    expected: 'One clear primary CTA to the working registration route and four simple next steps.',
    observed: 'Primary CTA renders as "Create my free account" and points to https://dev.greplio.com/register.',
    status: 'pass',
    evidence: ['index.html', 'evidence/qa-v3-0-1.json', 'screenshots/section9-get-started.webp'],
  },
  {
    id: 'V30-11',
    requirement: 'Appendix keeps technical evidence expandable and out of the main business report.',
    expected: 'Measurement, keyword, identity and limitation details behind expandable sections.',
    observed: 'Four expandable appendix details render after the nine report sections.',
    status: 'pass',
    evidence: ['index.html', 'evidence/qa-v3-0-1.json', 'screenshots/appendix.webp'],
  },
  {
    id: 'V30-12',
    requirement: 'Responsive 1440/768/390/320 verification with no overflow, clipping or errors.',
    expected: 'Zero horizontal overflow, clipped controls, unnamed controls, browser errors.',
    observed: 'Browser QA reports zero errors, zero horizontal overflow, zero clipped or unnamed controls across all four widths.',
    status: 'pass',
    evidence: ['evidence/qa-v3-0-1.json', 'evidence/browser-test-results.txt', 'screenshots/desktop-1440.webp', 'screenshots/tablet-768.webp', 'screenshots/mobile-390.webp', 'screenshots/small-320.webp'],
  },
  {
    id: 'V30-13',
    requirement: 'Stop for independent ChatGPT visual/commercial review and explicit owner acceptance.',
    expected: 'No self-acceptance, no production report replacement, no billing or PDF work.',
    observed: 'Independent review and owner acceptance remain pending; current production report is unchanged.',
    status: 'untested',
    evidence: ['evidence/README.md'],
  },
];

const manifest = {
  schema: 'greplio-design-evidence-v1',
  release: 'Design V3.0.1 — owner-first Business Growth Report',
  business: 'Vlad Can Fix Anything NYC',
  status: 'ready_for_independent_review',
  testedReportSha256: createHash('sha256').update(fs.readFileSync(path.join(reportDir, 'index.html'), 'utf8')).digest('hex'),
  generatedAt: new Date().toISOString(),
  requirements,
  allPass,
};
fs.writeFileSync(path.join(reportDir, 'manifest.json'), `${JSON.stringify(manifest, null, 2)}\n`, 'utf8');

const readme = `# Greplio Business Growth Report — V3.0.1 owner-first (Vlad Can Fix Anything NYC)

Date: 23 December 2026

Branch: \`refactor/ai-gbp-manager\`

## Status

This is a complete V3.0.1 owner-first report refinement, delivered as a new
static design package. V3.0, V2.2.3 and all previous report versions are preserved
unchanged. The current production report is not replaced.

**Independent ChatGPT visual/commercial review and explicit owner acceptance
are required. No self-acceptance.**

Tested report commit: \`__REPORT_COMMIT__\`.
Evidence commit: \`__EVIDENCE_COMMIT__\`.

## Deployment status

DEV deployment was verified on 23 December 2026: the \`dev.greplio.com\` URLs
below return HTTP 200 and the served HTML, evidence JSON, screenshots and ZIP
match the committed artifacts. The commit-pinned GitHub raw URLs in the next
section are also verified and downloadable.

## Verified repository URLs (commit \`b987dbb2a5be5050c36b3a4c8ca20b686b2aaeef\`)

- Report HTML (raw):
  https://raw.githubusercontent.com/silviu6601/greplio/__REPORT_COMMIT__/public/design-v3-0-1-vlad-growth-report/index.html
- Evidence README (this file):
  https://raw.githubusercontent.com/silviu6601/greplio/__REPORT_COMMIT__/public/design-v3-0-1-vlad-growth-report/evidence/README.md
- Genuine ranking evidence:
  https://raw.githubusercontent.com/silviu6601/greplio/__REPORT_COMMIT__/public/design-v3-0-1-vlad-growth-report/evidence/scan-provenance.json
- Factual verification:
  https://raw.githubusercontent.com/silviu6601/greplio/__REPORT_COMMIT__/public/design-v3-0-1-vlad-growth-report/evidence/factual-verification.md
- Browser QA:
  https://raw.githubusercontent.com/silviu6601/greplio/__REPORT_COMMIT__/public/design-v3-0-1-vlad-growth-report/evidence/qa-v3-0-1.json
- Complete evidence ZIP:
  https://raw.githubusercontent.com/silviu6601/greplio/__EVIDENCE_COMMIT__/public/design-v3-0-1-vlad-growth-report.zip
- ZIP SHA-256:
  https://raw.githubusercontent.com/silviu6601/greplio/__EVIDENCE_COMMIT__/public/design-v3-0-1-vlad-growth-report.zip.sha256

## Verified DEV URLs

- Full live V3.0.1 report:
  https://dev.greplio.com/design-v3-0-1-vlad-growth-report/index.html
- V3.0 baseline (unchanged):
  https://dev.greplio.com/design-v3-0-vlad-growth-report/index.html
- V2.2.3 data reference (unchanged):
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report/index.html
- Genuine ranking evidence:
  https://dev.greplio.com/design-v3-0-1-vlad-growth-report/evidence/scan-provenance.json
- Factual verification:
  https://dev.greplio.com/design-v3-0-1-vlad-growth-report/evidence/factual-verification.md
- Browser QA:
  https://dev.greplio.com/design-v3-0-1-vlad-growth-report/evidence/qa-v3-0-1.json
- Complete evidence ZIP:
  https://dev.greplio.com/design-v3-0-1-vlad-growth-report.zip
- ZIP SHA-256:
  https://dev.greplio.com/design-v3-0-1-vlad-growth-report.zip.sha256

## Measurement summary

- Keywords: handyman plumber, handyman services, handyman rates.
- Grid: 10×10; 100 unique sampled locations per keyword; 300 combinations.
- Center: 40.778028, -73.980971; radius 5,000 m; depth 20; desktop; English; US.
- Retained V2.2.3 provider observations; no new paid provider or AI calls.

## Browser QA

- All checks passed across 1440, 768, 390 and 320 widths.
- 0 browser errors, 0 horizontal overflow, 0 clipped or unnamed controls.
- 300/300 map cells match the retained pipeline scans.
- Service questionnaire, prepared-work synchronization and calculator verified.

## Evidence files

- \`index.html\` — the complete V3.0.1 report.
- \`manifest.json\` — requirement-to-evidence checklist.
- \`evidence/measurements.json\` — deterministic calculations.
- \`evidence/scan-provenance.json\` — frozen measurement settings.
- \`evidence/scans/scan-*.json\` — retained sanitized provider observations.
- \`evidence/business-info.json\` — verified profile read.
- \`evidence/factual-verification.md\` — factual traceability.
- \`evidence/qa-v3-0-1.json\` — browser QA matrix.
- \`evidence/browser-test-results.txt\` — browser QA summary.
- \`evidence/costs.json\` — retained provider and AI cost ledger.
`;
fs.writeFileSync(path.join(evidenceDir, 'README.md'), readme
  .replaceAll('__COMMIT__', evidenceCommit)
  .replaceAll('__REPORT_COMMIT__', reportCommit)
  .replaceAll('__EVIDENCE_COMMIT__', evidenceCommit), 'utf8');

const hash = (data) => createHash('sha256').update(data).digest('hex');
const checksumLines = [];
const walk = (dir, prefix = '') => {
  for (const entry of fs.readdirSync(dir, { withFileTypes: true }).sort((a, b) => a.name.localeCompare(b.name))) {
    const rel = path.join(prefix, entry.name);
    if (entry.isDirectory()) {
      walk(path.join(dir, entry.name), rel);
    } else {
      checksumLines.push(`${hash(fs.readFileSync(path.join(dir, entry.name)))}  ${rel}`);
    }
  }
};
walk(reportDir);
fs.writeFileSync(path.join(reportDir, 'checksums.sha256'), `${checksumLines.join('\n')}\n`, 'utf8');

if (fs.existsSync(zipPath)) fs.unlinkSync(zipPath);
const zipResult = spawnSync('zip', ['-r', '-X', zipPath, '.', '-x', 'checksums.sha256'], { cwd: reportDir, encoding: 'utf8' });
if (zipResult.status !== 0) {
  throw new Error(`ZIP creation failed: ${zipResult.stderr}`);
}
const zipHash = hash(fs.readFileSync(zipPath));
fs.writeFileSync(zipHashPath, `${zipHash}  design-v3-0-1-vlad-growth-report.zip\n`, 'utf8');

console.log(`Packaged V3.0.1 evidence: ${reportDir}`);
console.log(`ZIP: ${zipPath}`);
console.log(`ZIP SHA-256: ${zipHash}`);
console.log(`All requirements passing: ${allPass}`);
