import pathlib, html
out = pathlib.Path('public/design-final-candidate-01-vlad-growth-report')
rows = [
 ('Hero', 'Headline plus a separate supporting sentence.', 'One headline with both sentences.'),
 ('Pricing and account', 'Price panel in Section 6 and a separate account card in Section 7.', 'Section 6: calculator and one measurement accordion. Section 7: price, seven customer benefits, the 14 capabilities in an accordion, then the call to action.'),
 ('Section 1', 'Second-listing note below the searches; two searches shown.', 'Listing comparison first; plain-English meaning; all three searches explained; growth opportunity card.'),
 ('Label, share link', 'V2.2.3', 'FINAL-CANDIDATE-01.'),
 ('Detailed 10×10 grid', 'Always open.', 'Open by default; can be collapsed by click or keyboard. Extra space below the grid so the distance label no longer covers points on small screens.'),
 ('Be chosen', 'Competitor table and notes.', 'Adds a six-row customer decision factor table with linked source.'),
 ('Be contacted', 'Side-by-side details and questions.', 'Adds a card naming the second listing and its 68 reviews, and the website observation date.'),
 ('Actions', 'Opening list and action cards used different order and titles.', 'Same order, numbers and titles: profile, services, reviews.'),
 ('Draft description', 'Added unconfirmed claims (repairs, installations, property upkeep; apartments and homes).', 'Names only the services you select.'),
]
table = ''.join('<tr>' + ''.join(f'<td>{html.escape(c)}</td>' for c in r) + '</tr>' for r in rows)
shots = ''.join(f'<li>{w} px: <a href="screenshots/{w}.png?v=4">first screen</a> · <a href="screenshots/{w}-full.png?v=4">full page</a> · <a href="screenshots/{w}-grid-open.png?v=4">grid open</a> · <a href="screenshots/{w}-drafts-after-selection.png?v=4">drafts after selection</a> · <a href="screenshots/section1-{w}.png?v=4">Section 1</a> · <a href="screenshots/section6-{w}.png?v=4">Section 6</a> · <a href="screenshots/section7-{w}.png?v=4">Section 7</a> · <a href="screenshots/management-table-{w}.png?v=4">management table</a></li>' for w in (1440, 768, 390, 320))
(out / 'review.html').write_text(f'''<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>FINAL-CANDIDATE-01 review</title>
<style>body{{font:16px/1.5 system-ui,sans-serif;max-width:960px;margin:0 auto;padding:16px;color:#1f2937}}a{{color:#6523d0}}table{{border-collapse:collapse;width:100%;font-size:14px}}td,th{{border:1px solid #ddd;padding:8px;text-align:left;vertical-align:top;overflow-wrap:anywhere}}</style></head><body>
<h1>FINAL-CANDIDATE-01</h1><p>Awaiting independent visual review and owner acceptance.</p>
<p><a href="index.html">Open the report</a> · <a href="index.html" download="greplio-final-candidate-01.html">Download the .html file</a> · <a href="../design-v2-2-3-vlad-growth-report/index.html">V2.2.3 baseline</a> · <a href="before-section1-refinement.html">Previous report</a> · <a href="before-commercial-refinement.html">Before Sections 6–7</a> · <a href="previous.html">Earlier candidate</a> · <a href="qa.json">Check results</a></p>
<h2>Changes from V2.2.3</h2><table><thead><tr><th>Area</th><th>V2.2.3</th><th>Candidate</th></tr></thead><tbody>{table}</tbody></table>
<p>Kept: all sections, element IDs, inputs and buttons, the five competitors in the same order, and Sections 2–7 exactly as in the previous report. The five-row table is replaced by the 14-row accordion.</p>
<h2>Screenshots</h2><ul>{shots}</ul></body></html>''')
(out / 'README.md').write_text('''# Design FINAL-CANDIDATE-01 (2026-12-24)

Status: awaiting independent ChatGPT visual review and owner acceptance. Not self-accepted.

| ID | Requirement | Evidence (qa.json checks) |
| --- | --- | --- |
| FC-01 | V2.2.3 structure preserved | sections-, element-ids-, controls-preserved |
| FC-02 | Grid open by default, collapsible, numbers unchanged, null never 0 | grid-open-by-default, grid-collapses-and-reopens-by-keyboard, map *, no-point-hidden-by-label |
| FC-03 | Decision factors in Be chosen | index.html; six percentages read from the BrightLocal page on 24 December 2026 |
| FC-04 | Five competitors, sorted, listing highlighted | competitors-unchanged |
| FC-05 | Contact comparison, second listing | index.html, Be contacted |
| FC-06 | Same action order and titles | action-order |
| FC-07 | Zero preselected, drafts sync, confirmed only | none-preselected, description-selected-only, services-* , drafts-reset |
| FC-08 | 14 capabilities, 3 columns, one collapsed accordion | fourteen-capabilities, accordions-closed-by-default, management-details-opens-by-keyboard |
| FC-13 | Seven benefits, fixed order, icons, single column | seven-benefits-in-order |
| FC-14 | Sections 2–7 unchanged | sections-2-7-unchanged |
| FC-16 | Listing comparison first, no ownership assumed | section1-order, listing-comparison |
| FC-17 | All three searches with meaning; three links kept | three-searches, opportunity-links |
| FC-15 | Calculator kept, measurement notes collapsed | calculator *, measurement-details-opens-by-keyboard |
| FC-09 | ceil(99 / contribution) | calculator * |
| FC-11 | Approved single H1 | hero-headline |
| FC-12 | One closing section, existing destinations | one-pricing-block, conversion-contrast, conversion-destinations |
| FC-10 | 1440/768/390/320, self-contained | no-horizontal-overflow, no-errors-or-external-requests |

Availability was checked against the code: no code collects calls, website clicks or direction requests (RecurringManagementPlan still says they are available once connected); connection-dependent features are tested on sample data only. For dynamic parity, the benefit wording must adapt to the business category.

Open: early-cta@320 fails. The listing comparison above the exact headline puts the button at 805px on a 640px-high screen.

Static design candidate with retained 23 December 2026 data; no provider scans; no application code changed. No authenticated customer journey applies.

Open for dynamic parity: stored application data classifies Upper West Handyman & Repair as `internal_self` (350 m campus proximity rule in CompetitorIntelligenceService), although its name, address and website differ. The candidate keeps it as a separately listed competitor, as V2.2.3 does.
Limitation: grid markers are tight at 320 px, as in V2.2.3.

Rebuild: build-, qa- then review-design-final-candidate-01 in scripts/.
''')
