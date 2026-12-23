#!/usr/bin/env node

import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(__dirname, '..');
const publicRoot = path.join(root, 'public');
const sourcePath = path.join(publicRoot, 'design-v2-2-2-vlad-growth-report', 'index.html');
const sourceMeasurementsPath = path.join(
  publicRoot,
  'design-v2-2-2-vlad-growth-report',
  'evidence',
  'measurements.json',
);
const outputFolder = 'design-v2-2-3-vlad-growth-report';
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

const sectionTwoCss = `
  /* V2.2.3 Section 2: plain-language discovery and a live proposed-services list. */
  .ranking-plain { display: grid; gap: 12px; margin-top: 14px; }
  .ranking-plain-item { padding: 14px 16px; border: 1px solid var(--line); border-radius: 14px; background: var(--surface); }
  .ranking-plain-item h3 { margin: 0 0 6px; font-size: 16px; }
  .ranking-plain-item p { margin: 0; color: var(--ink-soft); font-size: 16px; line-height: 1.5; }
  .ranking-plain-item strong { color: var(--ink); }
  .service-chip.unconfirmed { background: var(--surface); border-color: var(--line); color: var(--ink-soft); }
  .service-chip.confirmed { background: var(--signal-positive-bg); border-color: var(--signal-positive); color: var(--signal-positive-text); }
  .preview-intro { margin: 0 0 12px; color: var(--ink-soft); font-size: 15px; line-height: 1.5; }
  .prepared-note { margin: 12px 0 0; color: var(--ink-soft); font-size: 14px; }
  .preview-panel .text-link { display: inline-block; margin-top: 10px; }
  @media (max-width: 379px) {
    .ranking-plain-item { padding: 12px; }
    .ranking-plain-item p { font-size: 15px; }
  }
`;

const sectionTwoHtml = `<section id="be-discovered" aria-labelledby="discover-title">
    <div class="container">
      <div class="section-head">
        <p class="kicker">2 · Be discovered</p>
        <h2 id="discover-title">Help more customers discover the jobs you do.</h2>
      </div>
      <p class="section-lede">The public Google profile did not show a services list, so that detail is unknown — not empty. I measured how often your 72nd Street listing appeared in three nearby Google Maps searches and found nine possible services on your website for you to confirm.</p>

      <div class="subsection-head">
        <p class="kicker">Sampled map searches</p>
        <h2>How easily customers could find your 72nd Street listing.</h2>
        <p>These are sampled Google Maps rankings from 100 nearby locations per search, not customer traffic. They describe only the audited 158 W 72nd St listing.</p>
      </div>

      <div class="card discover-card">
        <div class="card-head">
          <div>
            <span class="card-kicker">Sampled coordinate evidence</span>
            <h3>Your position in the sampled coordinate grid</h3>
          </div>
          <span class="badge badge-fact">Coordinate grid · not a street map</span>
        </div>

        <div class="keyword-controls" role="group" aria-label="Choose a search keyword">
          <button class="keyword-btn" type="button" data-keyword="handyman plumber" aria-pressed="true">Handyman plumber</button>
          <button class="keyword-btn" type="button" data-keyword="handyman services" aria-pressed="false">Handyman services</button>
          <button class="keyword-btn" type="button" data-keyword="handyman rates" aria-pressed="false">Handyman rates</button>
        </div>

        <div class="map-frame">
          <span class="map-north" aria-hidden="true">N ↑</span>
          <span class="map-extent" aria-hidden="true">About 5 km from center to each edge</span>
          <svg id="coordinate-map" viewBox="0 0 600 440" role="img" aria-labelledby="map-title map-desc">
            <title id="map-title">Sampled coordinate grid around 158 W 72nd St</title>
            <desc id="map-desc">Coordinate grid for handyman plumber: 16 positions 1 to 3, 56 positions 4 to 10, 23 positions 11 to 20, 5 not found within the first 20, and 0 unavailable measurements across 100 sampled locations.</desc>
            <rect class="map-background" x="0" y="0" width="600" height="440"></rect>
            <g id="map-grid" aria-hidden="true"></g>
            <g id="map-center" aria-hidden="true"></g>
            <g id="map-points"></g>
          </svg>
          <noscript><p class="method-note">Enable JavaScript to view the coordinate map. The counts are shown below.</p></noscript>
        </div>

        <ul class="map-stats" aria-label="Ranking categories">
          <li><span class="shape shape-top3" aria-hidden="true"></span><strong id="stat-top3">16</strong> positions 1–3</li>
          <li><span class="shape shape-top10" aria-hidden="true"></span><strong id="stat-top10">56</strong> positions 4–10</li>
          <li><span class="shape shape-top20" aria-hidden="true"></span><strong id="stat-top20">23</strong> positions 11–20</li>
          <li><span class="shape shape-none" aria-hidden="true"></span><strong id="stat-none">5</strong> not found in first 20</li>
          <li><span class="shape shape-unavailable" aria-hidden="true"></span><strong id="stat-unavailable">0</strong> unavailable measurements</li>
        </ul>
        <p class="map-summary" id="map-summary" aria-live="polite">Handyman plumber: the listing appeared in 95 of 100 sampled locations, with 16 in positions 1–3, 56 in positions 4–10, 23 in positions 11–20 and 0 unavailable measurements.</p>
        <p class="method-note">Numbered markers show observed positions 1–20. A red outline means not found within the first 20; a gray dashed outline means an unavailable measurement. This is a verified coordinate grid, not a street-map basemap. Sampled positions are appearances, not customer impressions.</p>
      </div>

      <div class="ranking-plain" aria-label="Plain-language explanation of each measured search">
        <article class="ranking-plain-item">
          <h3>“Handyman plumber”</h3>
          <p>Your listing appeared in the first 20 results in <strong>95 of 100</strong> sampled locations — and in the top three in <strong>16</strong> of them. This is the strongest measured search.</p>
        </article>
        <article class="ranking-plain-item">
          <h3>“Handyman services”</h3>
          <p>Your listing appeared in the first 20 results in <strong>12 of 100</strong> sampled locations and was never in the top three.</p>
        </article>
        <article class="ranking-plain-item">
          <h3>“Handyman rates”</h3>
          <p>Your listing did not appear in the first 20 results at any of the <strong>100</strong> sampled locations in this scan.</p>
        </article>
      </div>

      <div class="legend" role="img" aria-label="Ranking legend: green positions 1 to 3, light green positions 4 to 10, orange positions 11 to 20, red not found in the first 20, gray unavailable">
        <span><i class="seg-key seg-top3" aria-hidden="true"></i> Positions 1–3</span>
        <span><i class="seg-key seg-top10" aria-hidden="true"></i> Positions 4–10</span>
        <span><i class="seg-key seg-top20" aria-hidden="true"></i> Positions 11–20</span>
        <span><i class="seg-key seg-none" aria-hidden="true"></i> Not found in first 20</span>
        <span><i class="seg-key seg-unavailable" aria-hidden="true"></i> Unavailable</span>
      </div>
      <p class="method-note">These three searches are a sample of map visibility, not proof of visibility for every service you offer. Ranking appearances are not search volume, customer traffic or lost sales.</p>

      <div class="subsection-head">
        <p class="kicker">Your services</p>
        <h2>We found nine possible services on your website.</h2>
        <p>Confirm which services you currently offer, so Greplio can prepare a more detailed Google profile for you.</p>
      </div>

      <div class="card service-builder" id="service-questionnaire">
        <div class="question-banner">
          <div>
            <span class="card-kicker">One question for you</span>
            <h3>Which services do you currently offer?</h3>
            <p>Select only services you currently offer. The nine website-derived suggestions below remain unconfirmed until you choose them.</p>
          </div>
          <span class="status-chip status-attention">None preselected</span>
        </div>

        <div class="service-columns">
          <fieldset>
            <legend>Services you currently offer</legend>
            <div class="service-group">
              <p class="service-group-label" id="suggestion-list-label">Website-derived suggestions <span>Unconfirmed until selected</span></p>
              <div class="service-options" id="service-options" aria-labelledby="suggestion-list-label">
                <label class="service-option"><input type="checkbox" value="Plumbing"><span>Plumbing</span></label>
                <label class="service-option"><input type="checkbox" value="Electrical"><span>Electrical</span></label>
                <label class="service-option"><input type="checkbox" value="Maintenance"><span>Maintenance</span></label>
                <label class="service-option"><input type="checkbox" value="Carpentry"><span>Carpentry</span></label>
                <label class="service-option"><input type="checkbox" value="HVAC"><span>HVAC</span></label>
                <label class="service-option"><input type="checkbox" value="Mechanical repair"><span>Mechanical repair</span></label>
                <label class="service-option"><input type="checkbox" value="Installation"><span>Installation</span></label>
                <label class="service-option"><input type="checkbox" value="Project management"><span>Project management</span></label>
                <label class="service-option"><input type="checkbox" value="Construction"><span>Construction</span></label>
              </div>
            </div>

            <div class="owner-provided-group">
              <p class="service-group-label">Owner-provided information</p>
              <label class="service-option"><input id="other-service-toggle" type="checkbox" value="Other service"><span>I offer another service</span></label>
              <div class="other-service-field">
                <label for="other-service-name">Name of the additional service</label>
                <input id="other-service-name" type="text" maxlength="80" placeholder="Example: Drywall repair" disabled>
                <p class="other-service-help">Included only when you enter a name. Prototype only; not saved or published.</p>
              </div>
            </div>
          </fieldset>

          <div class="preview-panel">
            <div class="preview-head">
              <div>
                <span class="card-kicker">Greplio's proposed list</span>
                <h3>Proposed services list</h3>
              </div>
              <span class="status-chip selection-status" id="selection-status">No services confirmed</span>
            </div>
            <p class="preview-intro" id="service-preview-intro">Greplio found nine possible services on your website. They are suggestions until you confirm them.</p>
            <div class="service-chips" id="service-preview-list" aria-live="polite"></div>
            <p class="preview-summary" id="service-preview-summary" aria-live="polite"></p>
            <p class="confirm-note"><span id="service-count">0 confirmed services</span> · 9 suggestions. Nothing is treated as a service you offer until you select it.</p>
            <p class="prepared-note">Greplio can use the services you confirm to prepare the service list and business description for your approval. Nothing is published automatically.</p>
            <a class="text-link" href="#prepared-work">See the prepared drafts →</a>
            <p class="prototype-note">Prototype only: your selections are not saved or published. The same selection updates the prepared-work drafts below.</p>
          </div>
        </div>
      </div>
    </div>
  </section>`;

const oldWebsiteSelectionsLine = '      const websiteSelections = serviceInputs.filter((input) => input.checked).map((input) => input.value);';
const newWebsiteSelectionsLines = [
  '      const websiteSuggestions = serviceInputs.map((input) => input.value);',
  '      const websiteSelections = serviceInputs.filter((input) => input.checked).map((input) => input.value);',
].join('\n');

const oldPreviewListDeclaration = '    const previewList = document.getElementById(\'service-preview-list\');';
const newPreviewListDeclaration = [
  '    const previewList = document.getElementById(\'service-preview-list\');',
  '    const previewIntro = document.getElementById(\'service-preview-intro\');',
].join('\n');

const oldContainerLoop = [
  '      [previewList, preparedPreviewList].filter(Boolean).forEach((container) => {',
  '        container.replaceChildren();',
  '        selected.forEach((service) => {',
  '          const chip = document.createElement(\'span\');',
  '          chip.className = `service-chip${service.ownerProvided ? \' owner-provided\' : \'\'}`;',
  '          chip.textContent = service.ownerProvided ? `${service.name} (owner-provided)` : service.name;',
  '          chip.title = service.ownerProvided',
  '            ? \'Owner-provided service name entered in this prototype\'',
  '            : \'Website-derived suggestion selected by the owner in this prototype\';',
  '          container.appendChild(chip);',
  '        });',
  '      });',
].join('\n');

const newContainerLoop = [
  '      if (previewList) {',
  '        previewList.replaceChildren();',
  '        websiteSuggestions.forEach((service) => {',
  '          const confirmed = websiteSelections.includes(service);',
  '          const chip = document.createElement(\'span\');',
  '          chip.className = `service-chip${confirmed ? \' confirmed\' : \' unconfirmed\'}`;',
  '          chip.textContent = confirmed ? `${service} · confirmed` : service;',
  '          chip.title = confirmed',
  '            ? \'Confirmed by you in this prototype\'',
  '            : \'Website-derived suggestion, not yet confirmed\';',
  '          chip.setAttribute(\'aria-label\', confirmed ? `${service}, confirmed by you` : `${service}, unconfirmed website suggestion`);',
  '          previewList.appendChild(chip);',
  '        });',
  '        if (otherSelected) {',
  '          const chip = document.createElement(\'span\');',
  '          chip.className = \'service-chip owner-provided\';',
  '          chip.textContent = `${otherName} (owner-provided)`;',
  '          chip.title = \'Owner-provided service name entered in this prototype\';',
  '          chip.setAttribute(\'aria-label\', `${otherName}, owner-provided service`);',
  '          previewList.appendChild(chip);',
  '        }',
  '      }',
  '',
  '      if (preparedPreviewList) {',
  '        preparedPreviewList.replaceChildren();',
  '        selected.forEach((service) => {',
  '          const chip = document.createElement(\'span\');',
  '          chip.className = `service-chip${service.ownerProvided ? \' owner-provided\' : \'\'}`;',
  '          chip.textContent = service.ownerProvided ? `${service.name} (owner-provided)` : service.name;',
  '          chip.title = service.ownerProvided',
  '            ? \'Owner-provided service name entered in this prototype\'',
  '            : \'Website-derived suggestion selected by the owner in this prototype\';',
  '          preparedPreviewList.appendChild(chip);',
  '        });',
  '      }',
].join('\n');

const oldPreviewSummary = [
  '      if (previewSummary) {',
  '        previewSummary.textContent = selected.length === 0',
  '          ? needsOtherName',
  '            ? \'Add a name for the owner-provided service to include it.\'',
  '            : \'No services confirmed. Select only services you currently offer.\'',
  '          : `${selected.length} confirmed service${selected.length === 1 ? \'\' : \'s\'}: ${listText(selected.map((service) => service.name))}. Nothing has been saved or published.`;',
  '      }',
].join('\n');

const newPreviewSummary = [
  '      if (previewIntro) {',
  '        previewIntro.textContent = `Greplio found ${websiteSuggestions.length} possible services on your website. They are suggestions until you confirm them.`;',
  '      }',
  '      if (previewSummary) {',
  '        previewSummary.textContent = selected.length === 0',
  '          ? needsOtherName',
  '            ? \'Add a name for the owner-provided service to include it.\'',
  '            : `${websiteSuggestions.length} suggestions are shown as unconfirmed. Select only the services you currently offer.`',
  '          : `${selected.length} of ${websiteSuggestions.length} website suggestions confirmed${otherSelected ? \', plus your owner-provided service\' : \'\'}: ${listText(selected.map((service) => service.name))}. Nothing has been saved or published.`;',
  '      }',
].join('\n');

let html = sourceHtml;

html = replaceExact(html,
  '<title>Business Growth Report — Vlad Can Fix Anything NYC | V2.2.2 (Section 1)</title>',
  '<title>Business Growth Report — Vlad Can Fix Anything NYC | V2.2.3 (Section 2)</title>');
html = replaceExact(html,
  '<meta name="description" content="A concise customer acquisition plan for Vlad Can Fix Anything NYC, based on genuine 10×10 Google Maps and profile evidence observed 23 December 2026.">',
  '<meta name="description" content="A customer-first plan for Vlad Can Fix Anything NYC: how easily the 72nd Street listing was found, and which website services need confirmation.">');
html = replaceExact(html, 'Public data · Observed 23 December 2026 · Design V2.2.2',
  'Public data · Observed 23 December 2026 · Design V2.2.3');
html = replaceExact(html, '</style>', `${sectionTwoCss}\n</style>`);

const sectionTwoStart = html.indexOf('<section id="be-discovered"');
const sectionTwoEnd = html.indexOf('<section id="be-chosen"');
if (sectionTwoStart === -1 || sectionTwoEnd <= sectionTwoStart) {
  throw new Error('Section 2 block not found.');
}
html = html.slice(0, sectionTwoStart) + sectionTwoHtml + html.slice(sectionTwoEnd);

html = replaceExact(html, oldWebsiteSelectionsLine, newWebsiteSelectionsLines);
html = replaceExact(html, oldPreviewListDeclaration, newPreviewListDeclaration);
html = replaceExact(html, oldContainerLoop, newContainerLoop);
html = replaceExact(html, oldPreviewSummary, newPreviewSummary);

html = replaceExact(html,
  'https%3A%2F%2Fdev.greplio.com%2Fdesign-v2-2-2-vlad-growth-report%2Findex.html',
  'https%3A%2F%2Fdev.greplio.com%2Fdesign-v2-2-3-vlad-growth-report%2Findex.html');
html = replaceExact(html, '<p><strong>Greplio</strong> · Design V2.2.2 · Business Growth Report</p>',
  '<p><strong>Greplio</strong> · Design V2.2.3 · Business Growth Report</p>');

fs.mkdirSync(evidenceDir, { recursive: true });
fs.writeFileSync(path.join(outputDir, 'index.html'), html);

const measurements = {
  ...sourceMeasurements,
  schema: 'greplio-design-v2-2-3-measurements-v1',
  report_version: 'V2.2.3',
  baseline_report_version: 'V2.2.2',
  generated_at: new Date().toISOString(),
  section_two: {
    heading: 'Help more customers discover the jobs you do.',
    lede: 'The public Google profile did not show a services list, so that detail is unknown — not empty. I measured how often your 72nd Street listing appeared in three nearby Google Maps searches and found nine possible services on your website for you to confirm.',
    ranking_intelligence: {
      'handyman plumber': { found: 95, top3: 16, positions_4_to_10: 56, positions_11_to_20: 23, not_found: 5, unavailable: 0 },
      'handyman services': { found: 12, top3: 0, positions_4_to_10: 5, positions_11_to_20: 7, not_found: 88, unavailable: 0 },
      'handyman rates': { found: 0, top3: 0, positions_4_to_10: 0, positions_11_to_20: 0, not_found: 100, unavailable: 0 },
      scope: 'Audited 158 W 72nd St listing only. Ranking appearances are sampled map positions, not search volume, customer traffic or lost sales.',
    },
    service_intelligence: {
      heading: 'We found nine possible services on your website.',
      supporting: 'Confirm which services you currently offer, so Greplio can prepare a more detailed Google profile for you.',
      suggestions: ['Plumbing', 'Electrical', 'Maintenance', 'Carpentry', 'HVAC', 'Mechanical repair', 'Installation', 'Project management', 'Construction'],
      initial_confirmed_count: 0,
      preselected: false,
      owner_provided_option: true,
      unconfirmed_facts_policy: 'Unconfirmed suggestions never enter the generated business description as established business facts.',
    },
    prepared_work_link: '#prepared-work',
  },
};
fs.writeFileSync(path.join(evidenceDir, 'measurements.json'), `${JSON.stringify(measurements, null, 2)}\n`);

console.log(JSON.stringify({
  source_sha256: sourceSha,
  output: path.join(outputDir, 'index.html'),
  output_sha256: createHash('sha256').update(html).digest('hex'),
}, null, 2));
