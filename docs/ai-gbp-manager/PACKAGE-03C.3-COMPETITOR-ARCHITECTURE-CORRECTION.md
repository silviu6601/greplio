# Package 03C.3 — Competitor Intelligence Architectural Correction

Date: 2026-12-18. Branch: `refactor/ai-gbp-manager`.
Baseline: `432562280bbcfabc43665a68099fb0f85887f6be`.

Package 03 remains `Awaiting independent acceptance`. This package fixes root
causes, not only visible symptoms, and does not proceed to later packages.

## Root causes fixed

1. Commercial relevance was assigned deterministically from primary-category
   equality, so every same-category listing was labelled a direct competitor
   while the report elsewhere said direct competition had not been established.
2. Identity merging could silently collapse two listings that carried
   different stable place IDs or CIDs, and observation counts were summed
   without conflict checks.
3. The competitor interpretation prompt was told it must not correct code-owned
   relationships, so the AI could never abstain or correct a category-only
   misclassification.
4. The legacy `competitor_comparison` drove the customer comparison table and
   benchmark even when the authoritative intelligence validly contained zero
   qualified competitors.
5. Measurement status was computed by two different code paths, so Roto-Rooter
   and Rush listed the same offerings as both measured and unmeasured.
6. The comparison table showed a "Best sampled position" heading filled with
   top-three observation counts.
7. The blanket scope note claimed competitor photos and profile fields were not
   collected even though enriched profiles display description, website, hours
   and photo counts.
8. Standalone HTML artifacts referenced the live site stylesheet and assets.
9. Historical 03C.1 snapshots rendered `gap_opportunities` keys that did not
   exist yet, returning HTTP 500.

## Architectural changes

- `CompetitorIdentity` now merges strong identifiers first and only applies
  weak name/address or domain/address evidence when it does not join two groups
  with conflicting stable identifiers. Unresolved conflicts are preserved.
- Competitor rows carry two independent dimensions: `ownership` (audited,
  other location, same brand, internal self, internal competitor, franchise,
  independent, shared location, uncertain) and `relevance` (direct,
  offering-specific, indirect, search-only, irrelevant, uncertain).
- Deterministic code no longer assigns commercial relevance from category
  overlap. The Admin AI Brain `competitor_interpretation` v5 prompt receives
  evidence and returns per-candidate relevance with confidence, evidence,
  reason and explicit abstention. Deterministic fallback keeps every candidate
  as a search-result appearance.
- Measurement status now comes from one source (`LocalVisibilityService`
  offering rankings), eliminating contradictory measured/unmeasured offerings.
- `ProspectReportPresentation::competitorRows` and `competitorStats` no longer
  fall back to legacy comparison rows, show top-three/top-ten observation
  counts, and describe collected profile fields accurately.
- Geo-tracking selection excludes list-intent and pricing-fee queries and
  prefers category-grounded or verified-offering queries over unverified
  offering fragments.
- `StandaloneReportHtml` inlines the built CSS and neutralises external actions
  so offline HTML evidence is genuinely self-contained.
- Historical report rendering is defensive for older snapshot shapes.

## Validation

Seventeen existing reports were re-analysed through the normal application
pipeline with checkpoint reuse (no new Maps/Info provider spend) and fresh AI
generation. Three independent layers were produced:

- Deterministic structural, arithmetic, semantic and identity checks: 100/100
  for every report.
- Evidence-backed reference classifications for the previously failing
  identity scenarios (Hamill Family Play Zoo, Rush ED and UIC parking, Leo
  Burnett Building, Museum Campus, Eaglewood Resort, own-brand separation):
  100/100.
- Independent DeepSeek quality judge on exact rendered sections with a
  corrected rubric (100/147 is 68%, 8590-1577 is 7013, separate hotel
  properties and legitimate branches are not defects): average 81.0/100
  (range 74.4-83.8).

The independent intelligence gate of 90/100 is not yet met. The reports are
honest and identity-safe, but actionability and the clarity of some side-by-side
search tables still score below the target. This is reported honestly; Package
03C.3 is not self-accepted.

## Remaining limitations

- Same-name listings with different stable identifiers remain unresolved
  search-result appearances unless the AI establishes relevance.
- University of Illinois Hospital and UI Health are separate direct competitors
  sharing one domain; they are not yet linked to a shared organization record.
- The three sampled searches per business remain a small sample.
- Independent visual acceptance is pending ChatGPT review; Codex cannot inspect
  screenshots visually in this environment.

## Costs and evidence

Fresh competitor enrichment was reused from checkpoints. AI interpretation and
evaluation costs are recorded in
`public/package-03c3-evidence/costs.json` and the evaluation archive.
