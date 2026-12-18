# Package 03C.4 — Competitor Intelligence Stabilization

Status: implemented, awaiting independent acceptance.

Starting revision: `fd04a6dc3d7de20e44da7aa2d3b0c61b9a4e1d38`

## Scope

This is a focused stabilization package, not another competitor
architecture rewrite. It corrects the release-blocking measurement defect,
material presentation contradictions and unnecessary owner classification
workload, and records the remaining noncritical improvements in the backlog.

## Root causes

1. **Audited row showed zero top-three/top-ten observations.**
   `ProspectReportPresentation::competitorRows` was corrected in Package 03C.3,
   but the stored presentation snapshots were generated before that correction.
   `ReportSnapshot` only invalidated on data-field or `PRESENTATION_VERSION`
   changes, and the presentation version was not bumped. All 17 reports kept
   serving the stale snapshot with `top_three_cells = 0` and
   `top_ten_cells = 0` for the audited business.

   Fix: bump `ReportSnapshot::PRESENTATION_VERSION` to 7 so every completed
   report recomposes from the current deterministic code. The subject row is
   computed from the same `perKeywordRankings` source as the per-keyword
   section.

2. **Classifier contradictions.**
   The AI could return `direct`, `offering_specific` or `indirect` together
   with a reason saying the overlap was unconfirmed, or an `offering_specific`
   label that referenced no verified offering. This produced cafe-as-cafeteria
   and destination-area-as-museum style assertions.

   Fix: add deterministic post-processing in
   `CompetitorIntelligenceService`. Contradicted and abstained confirmed
   labels downgrade to `search_only`. `offering_specific` must reference a
   verified offering from the service inventory. A public
   `reconcileIntelligence()` re-applies the same rules to stored snapshots and
   to report rendering, so tightened rules cannot leave old data inconsistent.

3. **Cross-section terminology inconsistency.**
   `indirect` and `offering_specific` were both stored in the
   `service_specific` bucket but summarised together as
   "offering-specific competitors". The summary and count badges now separate
   direct competitors, offering-specific competitors and broader alternatives.

4. **Owner workload.**
   The default report asked the owner to classify every unconfirmed
   search-result listing. That recommendation was removed. Unconfirmed
   listings remain visible in an expandable disclosure with an optional
   correction note; the owner is not asked to review dozens of listings.

5. **Standalone HTML portability.**
   Standalone artifacts still referenced the remote Livewire script. External
   script tags are now removed so the offline HTML renders without remote
   application JavaScript.

## Measurement reconciliation

All 17 frozen fixtures reconcile exactly with their expected valid, top-three
and top-ten observations, and with the rendered Full Business Comparison
table. See
`public/package-03c4-evidence/measurement-reconciliation.json`.

## Evaluation

The stabilization evaluation runs deterministic structural checks and a
reviewed reference layer. Empty reference checks are reported as `UNTESTED`,
and unsupported rule types produce an explicit evaluation error. Paid
independent AI judging was not repeated in this stabilization package; the
90/100 independent intelligence target remains a future acceptance
requirement for the integrated Growth Opportunity Engine milestone.

## Costs

No new DataForSEO provider spend. New AI interpretation spend is recorded in
`public/package-03c4-evidence/cost-report.json`. The previous 03C.3 cost
discrepancy is an aggregation-definition difference, not evidence of a billing
defect; complete cost reconciliation is backlogged.

## Evidence

- Live report URLs: `public/package-03c4-evidence/report-urls.json`
- Standalone HTML: `public/package-03c4-evidence/standalone-html/`
- Desktop/mobile/section screenshots:
  `public/package-03c4-evidence/screenshots/`
- Measurement reconciliation:
  `public/package-03c4-evidence/measurement-reconciliation.json`
- Evaluation: `public/package-03c4-evidence/evaluation.json`
- Reference expectations:
  `public/package-03c4-evidence/reference-expectations.json`
- HTML review: `public/package-03c4-evidence/html-review.json`
- Cost report: `public/package-03c4-evidence/cost-report.json`
