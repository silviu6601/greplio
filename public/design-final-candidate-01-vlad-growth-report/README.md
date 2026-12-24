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
