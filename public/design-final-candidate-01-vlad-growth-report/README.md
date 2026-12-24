# Design FINAL-CANDIDATE-01 (2026-12-24)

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
| FC-08 | Five monthly rows | monthly-five-rows |
| FC-09 | ceil(99 / contribution) | calculator * |
| FC-11 | Approved single H1 | hero-headline |
| FC-12 | One closing section, existing destinations | one-pricing-block, conversion-contrast, conversion-destinations |
| FC-10 | 1440/768/390/320, self-contained | no-horizontal-overflow, no-errors-or-external-requests |

Static design candidate with retained 23 December 2026 data; no provider scans; no application code changed. No authenticated customer journey applies.

Open for dynamic parity: stored application data classifies Upper West Handyman & Repair as `internal_self` (350 m campus proximity rule in CompetitorIntelligenceService), although its name, address and website differ. The candidate keeps it as a separately listed competitor, as V2.2.3 does.
Limitation: grid markers are tight at 320 px, as in V2.2.3.

Rebuild: python3 -I scripts/build-design-final-candidate-01.py && node scripts/qa-design-final-candidate-01.mjs
