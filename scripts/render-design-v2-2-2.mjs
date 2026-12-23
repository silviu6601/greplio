#!/usr/bin/env node

import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(__dirname, '..');
const publicRoot = path.join(root, 'public');
const sourcePath = path.join(publicRoot, 'design-v2-2-1-1-vlad-growth-report', 'index.html');
const sourceMeasurementsPath = path.join(
  publicRoot,
  'design-v2-2-1-1-vlad-growth-report',
  'evidence',
  'measurements.json',
);
const outputFolder = 'design-v2-2-2-vlad-growth-report';
const outputDir = path.join(publicRoot, outputFolder);
const evidenceDir = path.join(outputDir, 'evidence');

const sourceHtml = fs.readFileSync(sourcePath, 'utf8');
const sourceSha = createHash('sha256').update(sourceHtml).digest('hex');
const sourceMeasurements = JSON.parse(fs.readFileSync(sourceMeasurementsPath, 'utf8'));

const replaceExact = (html, oldText, newText) => {
  if (!html.includes(oldText)) {
    throw new Error(`Replacement target not found: ${JSON.stringify(oldText.slice(0, 90))}`);
  }
  return html.replace(oldText, newText);
};

const sectionOneCss = `
  /* V2.2.2 Section 1: five-second comprehension and compact visibility bars. */
  .section1-plain { margin: 10px 0 16px; color: var(--ink-soft); font-size: 15px; line-height: 1.5; }
  .visibility-stack { display: grid; gap: 12px; }
  .visibility-card { padding: 14px; border: 1px solid var(--line); border-radius: 14px; background: var(--surface); }
  .visibility-head h3 { margin: 0 0 6px; font-size: 16px; }
  .visibility-head p { margin: 0; color: var(--ink); font-size: 15px; }
  .visibility-head p span { color: var(--ink-soft); }
  .segmented-bar { display: flex; height: 14px; gap: 2px; margin-top: 12px; border-radius: 999px; overflow: hidden; background: var(--muted); }
  .segmented-bar .seg { display: block; height: 100%; min-width: 0; }
  .seg-top3 { background: var(--rank-top3); }
  .seg-top10 { background: var(--rank-top10); }
  .seg-top20 { background: var(--rank-top20); }
  .seg-none { background: var(--rank-not-found); }
  .seg-unavailable { background: var(--rank-unavailable); }
  .visibility-breakdown { display: flex; flex-wrap: wrap; gap: 6px 12px; margin-top: 9px; color: var(--ink-soft); font-size: 12px; font-variant-numeric: tabular-nums; }
  .visibility-breakdown span { display: inline-flex; align-items: center; gap: 5px; }
  .visibility-breakdown strong { color: var(--ink); }
  .legend { display: flex; flex-wrap: wrap; gap: 7px 14px; margin-top: 14px; padding: 12px 14px; border: 1px solid var(--line); border-radius: 12px; background: var(--page); color: var(--ink-soft); font-size: 12px; }
  .legend span { display: inline-flex; align-items: center; gap: 6px; }
  .seg-key { width: 10px; height: 10px; border-radius: 3px; flex: 0 0 auto; }
  .discovery-note { margin-top: 14px; padding: 16px; border: 1px solid var(--signal-fact-border); border-radius: 16px; background: var(--signal-fact-bg); }
  .discovery-note p { margin: 8px 0 6px; color: var(--ink); font-size: 15px; line-height: 1.45; }
  .discovery-note .text-link { color: var(--signal-fact); }
  @media (max-width: 379px) {
    .visibility-head p { font-size: 14px; }
    .legend { gap: 6px 10px; }
  }
`;

const heroHtml = `      <div class="hero-top">
        <div class="business-identity" aria-label="Reported business">
          <span class="biz-avatar" aria-hidden="true">V</span>
          <span class="business-identity-text">
            <strong>Vlad Can Fix Anything NYC</strong>
            <span>158 W 72nd St, New York, NY 10023</span>
          </span>
        </div>
        <p class="kicker">1 · Personalized growth summary</p>
        <h1 id="growth-title">Customers near you often see other handymen first.</h1>
        <p class="hero-supporting">Here are three changes to help more customers find and choose you.</p>
        <p class="lede">We checked how easily customers can find your 72nd Street Google listing when searching nearby.</p>
        <div class="hero-actions">
          <a class="btn btn-primary" href="#growth-actions">Show me my 3 growth opportunities</a>
          <span class="hero-note">Free report. Nothing is published without your approval.</span>
        </div>
      </div>

      <div class="card opening-panel">
        <div class="opening-panel-head">
          <span class="card-kicker">Sampled Google Maps visibility</span>
          <span class="opening-caption">100 nearby locations per search</span>
        </div>

        <p class="section1-plain">These are sampled Google Maps rankings, not customer traffic. They show how often the audited 158 W 72nd St listing appeared in the first 20 results.</p>

        <div class="visibility-stack">
          <article class="visibility-card">
            <div class="visibility-head">
              <h3>Someone searches “handyman plumber”</h3>
              <p><strong>Found in 95 of 100 locations.</strong> <span>16 in the top three.</span></p>
            </div>
            <div class="segmented-bar" role="img" aria-label="handyman plumber: 16 positions 1 to 3, 56 positions 4 to 10, 23 positions 11 to 20, 5 not found in the first 20, 0 unavailable">
              <span class="seg seg-top3" style="width:16%"></span>
              <span class="seg seg-top10" style="width:56%"></span>
              <span class="seg seg-top20" style="width:23%"></span>
              <span class="seg seg-none" style="width:5%"></span>
              <span class="seg seg-unavailable" style="width:0%"></span>
            </div>
            <div class="visibility-breakdown" aria-hidden="true">
              <span><strong>16</strong> positions 1–3</span>
              <span><strong>56</strong> positions 4–10</span>
              <span><strong>23</strong> positions 11–20</span>
              <span><strong>5</strong> not found</span>
            </div>
          </article>

          <article class="visibility-card">
            <div class="visibility-head">
              <h3>Someone searches “handyman services”</h3>
              <p><strong>Found in 12 of 100 locations.</strong> <span>None in the top three.</span></p>
            </div>
            <div class="segmented-bar" role="img" aria-label="handyman services: 0 positions 1 to 3, 5 positions 4 to 10, 7 positions 11 to 20, 88 not found in the first 20, 0 unavailable">
              <span class="seg seg-top3" style="width:0%"></span>
              <span class="seg seg-top10" style="width:5%"></span>
              <span class="seg seg-top20" style="width:7%"></span>
              <span class="seg seg-none" style="width:88%"></span>
              <span class="seg seg-unavailable" style="width:0%"></span>
            </div>
            <div class="visibility-breakdown" aria-hidden="true">
              <span><strong>0</strong> positions 1–3</span>
              <span><strong>5</strong> positions 4–10</span>
              <span><strong>7</strong> positions 11–20</span>
              <span><strong>88</strong> not found</span>
            </div>
          </article>
        </div>

        <div class="legend" role="img" aria-label="Legend: green positions 1 to 3, light green positions 4 to 10, orange positions 11 to 20, red not found in first 20, gray unavailable">
          <span><i class="seg-key seg-top3" aria-hidden="true"></i> Positions 1–3</span>
          <span><i class="seg-key seg-top10" aria-hidden="true"></i> Positions 4–10</span>
          <span><i class="seg-key seg-top20" aria-hidden="true"></i> Positions 11–20</span>
          <span><i class="seg-key seg-none" aria-hidden="true"></i> Not found in first 20</span>
          <span><i class="seg-key seg-unavailable" aria-hidden="true"></i> Unavailable</span>
        </div>
        <p class="opening-method">Genuine 10×10 sample · 100 Google Maps locations per search · observed 23 December 2026. These are sampled rankings, not customer traffic. The detailed coordinate map is in Section 2.</p>
      </div>

      <div class="card discovery-note">
        <span class="card-kicker">Something worth checking</span>
        <p>We found another Google listing with your business name and website, at 254 W 98th St, with 68 reviews. Is this also your business?</p>
        <a class="text-link" href="#move-contact">See the contact check →</a>
      </div>

      <nav id="growth-priorities" class="priority-panel" aria-labelledby="priority-title">
        <h2 id="priority-title">Your 3 growth opportunities</h2>
        <ol class="priority-list">
          <li>
            <a href="#move-contact">
              <span class="priority-index" aria-hidden="true">1</span>
              <span class="priority-copy"><strong>Confirm the right Google profile.</strong> Help customers reach the right business.</span>
            </a>
          </li>
          <li>
            <a href="#move-services">
              <span class="priority-index" aria-hidden="true">2</span>
              <span class="priority-copy"><strong>Make your services easier to discover.</strong> Show customers the jobs you actually do.</span>
            </a>
          </li>
          <li>
            <a href="#move-reviews">
              <span class="priority-index" aria-hidden="true">3</span>
              <span class="priority-copy"><strong>Build trust with more genuine reviews.</strong> Help customers choose your business with confidence.</span>
            </a>
          </li>
        </ol>
      </nav>`;

let html = sourceHtml;

html = replaceExact(html,
  '<title>Business Growth Report — Vlad Can Fix Anything NYC | V2.2.1.1 (Genuine 10×10)</title>',
  '<title>Business Growth Report — Vlad Can Fix Anything NYC | V2.2.2 (Section 1)</title>');
html = replaceExact(html, 'Public data · Observed 23 December 2026 · Design V2.2.1.1',
  'Public data · Observed 23 December 2026 · Design V2.2.2');
html = replaceExact(html, '</style>', `${sectionOneCss}\n</style>`);

const heroStart = html.indexOf('<div class="hero-top">');
const heroEnd = html.indexOf('</nav>', html.indexOf('id="growth-priorities"')) + '</nav>'.length;
if (heroStart === -1 || heroEnd <= heroStart) {
  throw new Error('Section 1 hero/perspectives block not found.');
}
html = html.slice(0, heroStart) + heroHtml + html.slice(heroEnd);

html = replaceExact(html,
  'https%3A%2F%2Fdev.greplio.com%2Fdesign-v2-2-1-1-vlad-growth-report%2Findex.html',
  'https%3A%2F%2Fdev.greplio.com%2Fdesign-v2-2-2-vlad-growth-report%2Findex.html');
html = replaceExact(html, '<p><strong>Greplio</strong> · Design V2.2.1.1 · Business Growth Report</p>',
  '<p><strong>Greplio</strong> · Design V2.2.2 · Business Growth Report</p>');

fs.mkdirSync(evidenceDir, { recursive: true });
fs.writeFileSync(path.join(outputDir, 'index.html'), html);

const measurements = {
  ...sourceMeasurements,
  schema: 'greplio-design-v2-2-2-measurements-v1',
  report_version: 'V2.2.2',
  baseline_report_version: 'V2.2.1.1',
  generated_at: new Date().toISOString(),
  section_one: {
    headline: 'Customers near you often see other handymen first.',
    supporting: 'Here are three changes to help more customers find and choose you.',
    lead: 'We checked how easily customers can find your 72nd Street Google listing when searching nearby.',
    visibility: {
      'handyman plumber': { found: 95, top3: 16, positions_4_to_10: 56, positions_11_to_20: 23, not_found: 5, unavailable: 0 },
      'handyman services': { found: 12, top3: 0, positions_4_to_10: 5, positions_11_to_20: 7, not_found: 88, unavailable: 0 },
    },
    opportunities: [
      { title: 'Confirm the right Google profile.', detail: 'Help customers reach the right business.', target: '#move-contact' },
      { title: 'Make your services easier to discover.', detail: 'Show customers the jobs you actually do.', target: '#move-services' },
      { title: 'Build trust with more genuine reviews.', detail: 'Help customers choose your business with confidence.', target: '#move-reviews' },
    ],
  },
};
fs.writeFileSync(path.join(evidenceDir, 'measurements.json'), `${JSON.stringify(measurements, null, 2)}\n`);

console.log(JSON.stringify({
  source_sha256: sourceSha,
  output: path.join(outputDir, 'index.html'),
  output_sha256: createHash('sha256').update(html).digest('hex'),
}, null, 2));
