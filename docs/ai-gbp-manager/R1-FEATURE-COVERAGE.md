# R1 feature coverage matrix

**Release:** R1 Complete Free Growth Audit
**Tested implementation:** `8f070b8c7d707ef11d8f66b821dfc63d922e9a82`
**Evidence delivery:** `ec1bcea65e8992042073d350e2afef1bde048766`
**Current branch head:** `aaa5699dc14b70e1d292aa1d3c8c4f4aada7ca06`
**Prepared:** 19 December 2026

**Latest independent review:** `bb5e191adc69ecff9de53b035460e0ca541ae269` — local functional clearance to advance R2. The matrix below preserves the historical remediation baseline; see the fresh-evidence addendum for superseding observations. Formal quality and DEV acceptance remain open.

This matrix describes what a business owner actually receives through the
normal public application, not what source files, database columns or test
assertions exist in isolation. "Implemented and awaiting independent
verification" means Codex has verified the code path and evidence, but the
independent ChatGPT reviewer has not yet issued browser/visual acceptance.

Status vocabulary:

- **IAV** — Implemented and awaiting independent verification
- **Partial** — Partially implemented
- **Missing** — Missing from the public experience
- **Blocked** — Implemented but blocked by an external dependency
- **Deferred** — Deliberately deferred by the roadmap
- **N/A** — Not applicable to the public audit

| # | Feature | Status | Implementation and source | Actual data source | Missing or blocked item |
|---|---|---|---|---|---|
| 01 | Business finder and exact listing selection | IAV | `PublicProspectAnalysis`, `PublicProspectDiscoveryService`, Google Places autocomplete. | Google Maps/Places selection passed to DataForSEO business detail. | Full browser journey is not visually accepted by Codex. |
| 02 | Business identity and service area | IAV | `ProspectReportPresentation::identityVerification`, `businessOverview`, stored `business_snapshot`. | Public Google Business data and exact place/CID where available. | Service-area confidence wording must be visually checked. |
| 03 | Automated business understanding | IAV | `BusinessUnderstandingService`, `GrowthIntelligence`, Admin AI Brain prompts. | Structured profile evidence, website and reviews. | AI output is retained-evidence for current sample; no fresh paid run in this evidence-only task. |
| 04 | Keyword recommendations and selection | IAV | `KeywordIntelligenceService`, `QueryTaxonomy`, public audit flow. | DataForSEO Google Ads search volume and candidate intent. | Fresh unseen keyword run not executed in this evidence-only task. |
| 05 | Audit generation and progress | IAV | `PublicProspectAnalysis`, `BuildProspectReportJob`, queue polling. | Provider + AI pipeline. | Partial-failure recovery is implemented; needs browser proof. |
| 06 | Executive business summary | IAV | `UnifiedGrowthPlan`, `ProspectReportPresentation`, `growth-summary` partial. | Same Growth Opportunity Engine snapshot as the plan. | R1a/R1b fixes need independent browser review. |
| 07 | Complete applicable GBP field inventory | IAV | `ComprehensiveProfileAuditService`, `ProfileChecklist`, report sections. | Public GBP fields where available. | Unavailable public data must remain "unknown", not "missing". |
| 08 | Categories and services | IAV | `ServiceDiscoveryService`, service inventory presentation. | Public categories and service items. | Confirmed vs candidate service distinction must be visually verified. |
| 09 | Attributes and accessibility | IAV | `ProfileChecklist`, grouped attributes partial. | Public GBP attributes. | Attribute absence is only an observed limitation. |
| 10 | Hours and special hours | IAV | `openingHours`, report presentation. | Public hours where returned. | Special-hours interpretation needs independent review. |
| 11 | Contact information and website links | IAV | `businessOverview`, `profileFindings`, `source_comparison`. | Public profile and authorized profile where connected. | Deljo-style call-tracking mismatch remains an uncertainty, not a defect. |
| 12 | Local commercial keyword research | IAV | `KeywordIntelligenceService`, demand tables. | DataForSEO Google Ads search volume. | Demand is never converted into guaranteed leads. |
| 13 | Geographic demand and search-volume evidence | IAV | `KeywordIntelligenceService`, report tables and PDF. | Same keyword source. | Fresh volume evidence not executed in this evidence-only task. |
| 14 | Geographic ranking and heatmaps | IAV | `GeographicRankingScanService`, `LocalVisibilityService`, heatmaps. | DataForSEO Google Maps advanced grids. | Fresh 7x7 grid validation not executed in this evidence-only task. |
| 15 | Competitor intelligence | IAV | `CompetitorIntelligenceService`, `CompetitorIdentity`, report sections. | Maps results plus service identity checks. | Edge cases are logged in `BACKLOG.md`. |
| 16 | Growth opportunities | IAV | `GrowthOpportunityEngine` eligibility fix, `growth-opportunities` partial. | Persisted engine snapshot. | R1a behavior now covered by tests; independent runtime review pending. |
| 17 | Reputation intelligence | IAV | `ProspectReportPresentation::reputation`, `ReviewThemeService`. | Public Google reviews where retrievable. | Sample-size limits are rendered; fresh review retrieval not executed in this evidence-only task. |
| 18 | Review activity and owner replies | IAV | `reviewsActivity`, `reviewCoverage`. | Public review data. | Observed replies are sample-based, never all reviews. |
| 19 | Review themes and prepared reply examples | IAV | `ReviewThemeService`, `ReviewReplyDraftService`, Admin AI Brain. | Actual retrieved written reviews. | No sensitive admissions or purchased-review behavior. |
| 20 | Google post activity | IAV | `postActivity`, stored public post data. | DataForSEO My Business updates where supported. | A no-result response is not presented as proof of never posting. |
| 21 | Photography intelligence | Partial | `photo_shot_list`, report section. | Prepared work and public photo counts. | Recommendations depend on retained evidence; fresh photo data not executed in this evidence-only task. |
| 22 | Personalized content recommendations | Partial | `ContentManagerService`, `content_ideas`, report section. | Verified services and reviews. | Connected scheduling/publishing remains R2/R4. |
| 23 | Website and conversion intelligence | Partial | `ControlledWebsiteCollector`, website evidence, report section. | Crawled public website with incomplete-crawl distinction. | Incomplete crawls never become confirmed missing pages. |
| 24 | AI search visibility measurement status | IAV | `aiSearchVisibility`. | Explicit unmeasured statement; no assistant rankings claimed. | Advanced AI search is deferred by roadmap. |
| 25 | Prepared improvements | IAV | `PreparedWorkService`, `PreparedWorkReadiness`, report sections. | Real profile and service findings. | Optional drafts are separated from required business changes. |
| 26 | Owner questions | IAV | `ownerQuestions`, `UnifiedGrowthPlan` week one. | Only genuinely uncertain facts and service confirmations. | No unnecessary professional SEO research is requested. |
| 27 | Integrated 30-day growth plan | IAV | `UnifiedGrowthPlan::weeks`, HTML/PDF week rendering. | Same GOE snapshot and prepared work. | Overflow is deferred visibly; all weeks stay 1–4. |
| 28 | Adjustable commercial break-even calculator | IAV | `calculatorProfile`, Alpine calculator and PDF. | Owner-provided assumptions only. | No invented revenue or profit outcomes. |
| 29 | $99/month AI Manager offer | IAV | `aiManagerPricePerLocation`, trust statement, offer section. | Static product price and capability status. | Purchase remains unavailable until later release. |
| 30 | Actual CTA destination | IAV | `report-content` forms to `prospect-reports.convert`. | Live route, CSRF-protected POST. | Browser click test is part of independent acceptance. |
| 31 | Responsive desktop and mobile experience | Partial | `report-content`, Tailwind utilities, retained 320/390/768/1440 screenshots. | Retained standalone HTML. | Codex cannot self-award visual acceptance. |
| 32 | PDF analytical consistency | IAV | `ProspectReportPdf`, parity tests. | Same presentation service. | PDF redesign is deferred until HTML is accepted. |
| 33 | Report snapshot and JSON parity | IAV | `ReportSnapshot` version 10, snapshot JSON, parity tests. | Stored analytical fields and recomputed presentation. | Legacy presentations upgrade without rewriting measurements. |
| 34 | Cost tracking and error recovery | IAV | `ProspectBudgetService`, reservation/settlement, `ProspectEvent`. | Reserved/spent usage and provider cost events. | Public and internal limits are now separate. No fresh paid run was executed for this evidence-only task. |
| 35 | Evidence provenance and data-use safeguards | IAV | `ProspectSettingsService`, rights reviews, retention commands. | Provider rights records and audit trail. | Fresh external run still requires budget authorization. |

## Evidence references

- Current remediation evidence: `greplio-r1-remediation.zip`, SHA-256
  `2efcdfe5eb56b459ab5811da6879b542591411e34af10cb3442bca0598c084b6`.
  GitHub release tag `r1-remediation-8f070b8c`.
- Directly inspectable Git artifacts:
  `docs/ai-gbp-manager/evidence/r1/2026-12-19-8f070b8c/`. The folder includes
  the three self-contained HTML reports, matching PDFs, sanitized analytical
  JSON, desktop and mobile screenshots, section screenshots, browser-journey
  captures, test logs, budget investigation, deployment dependency and cost
  estimate.
- Fresh real-business validation:
  `docs/ai-gbp-manager/evidence/r1/2026-12-19-fresh-validation/`. This folder
  contains three previously unseen US audits (plumbing, HVAC and another
  industry) with genuine DataForSEO and AI generation evidence, browser
  journey captures, budget verification, costs and test logs.
- Older recovered archive, preserved for before-and-after comparison:
  `greplio-r1-unified-plan-evidence-v2.zip`, SHA-256
  `afdac38bccf6b68b2d35fea5f401849ec562366e5679f9bcb0e082c13d44b2a5`.
- Focused test files: `tests/Unit/UnifiedGrowthPlanTest.php`, `tests/Feature/GrowthOpportunityEngineTest.php`, `tests/Feature/ProspectReportParityTest.php`, `tests/Feature/ProspectReportRenderingTest.php`, `tests/Feature/ProspectReportRevisionTest.php`, `tests/Unit/ProspectReportPdfTest.php`.
- Source roots: `app/Services/Prospects`, `app/Http/Controllers`, `app/Livewire/PublicProspectAnalysis.php`, `resources/views/components/prospects`, `resources/views/prospects`.



## Fresh-evidence addendum · Independent review · 19 December 2026

The fresh-provider source inputs and three final replay HTML/PDF/JSON sets supersede the earlier evidence-only status. Independent ZIP integrity and 134 indexed Git file hashes passed. No fresh calls or application reruns were performed by the reviewer.

| Matrix rows | Latest evidence | Remaining gap |
|---|---|---|
| 01–05 | Radiant autocomplete, selected location and report opened; three fresh provider source audits followed by final replays. | Queued/progress screenshot duplicates completed report; distinct commercial keyword selection needs optimization. |
| 06, 16, 25–27, 32–33 | All three HTML/PDF plan examples agree on priorities and no week five; two no-high-confidence cases and one deterministic fallback with three priorities. | Full independent rubric, runtime and historical regression acceptance remain open. |
| 12–15 | Fresh measured demand/ranking evidence, scope and missing-demand wording inspected. | Near-duplicate keyword variants, measured-query consistency, competitor edge cases and full raw-point verification remain optimization/acceptance items. |
| 17–23 | Sections present on fresh reports with actual public observations and prepared work. | No claim that all owner questions, photos or recommendations are fully accepted. Connected work remains R2/R4. |
| 28–31 | Calculator interaction and standalone registration captured in local browser; desktop/mobile visual samples inspected. | Inline conversion enters provider sign-in; local HTTP does not prove DEV HTTPS, keyboard behavior or actual-owner use. Length/density deferred. |
| 34–35 | Shared USD 100/day development ceiling active; USD 2.583164 commitment, USD 1.140044 successful accounted usage. | Verify isolated test database/worker, provider rights, and independent live environment before paid connected validation. |

See the [independent decision](RELEASE-CHECKPOINTS.md#independent-r1-fresh-evidence-decision--19-december-2026). Local functional advancement is not formal independent acceptance or release to production.
