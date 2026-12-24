# Greplio Profile Optimization Score V1.1 (proposed)

Status: awaiting independent review and explicit owner approval (24 December 2026).
Not wired into any live report, customer screen or seeder.

## Sources of truth
- Weights, checks, criteria, bands, thresholds, priority values: `config/profile_score.php`.
- Readable specification, source-to-rule matrix and Vlad breakdown are generated from it:
  https://dev.greplio.com/design-final-candidate-02-vlad-growth-report/scoring-specification.html
  https://dev.greplio.com/design-final-candidate-02-vlad-growth-report/research-matrix.html
  https://dev.greplio.com/design-final-candidate-02-vlad-growth-report/vlad-breakdown.html
- Code: `app/Services/ProfileOptimization/Score/`, command `profile-score:evaluate {report}`.
- It sits beside the older six-dimension `ProfileReadinessScore` (method 8), which is unchanged.
  Which one existing reports use after approval is an open owner decision.

## Implementation table
| ID | Behaviour | Code | Proof |
|---|---|---|---|
| PS-01 | Versioned weights and checks, each totalling 100 | config | test_weights_total_one_hundred |
| PS-02 | PASS/PARTIAL/FAIL/UNKNOWN/NOT_APPLICABLE maths, coverage thresholds | ProfileScoreEngine | engine tests |
| PS-03 | Bands on the displayed integer | ProfileScoreEngine::band | test_band_boundaries |
| PS-04 | Public-source empty values stay UNKNOWN | ProfileScoreEvidence | unknown-data tests |
| PS-05 | Competitor median with validity rules | ProfileScoreEvidence::competitors | review and nearby-business tests |
| PS-06 | Integrity flags without deductions | ProfileScoreEvidence::flags | conflict test; vlad-breakdown |
| PS-07 | AI states validated against rubric and evidence refs | ProfileScoreAiAssessor | test_unsupported_ai_assessments_become_unknown; execution record |
| PS-08 | Priority order (integrity, then value per effort) | ProfileScoreEngine::priorities | priorities test |
| PS-09 | Per-check evidence record and reproducibility | EvaluateProfileScore | rerun on the stored assessment matched |
| PS-10 | Section 1 component, table, methodology | build-design-final-candidate-02.py | qa.json |

No schema change and no migration. Rollback: remove the new files; the only persisted rows are one
inactive draft prompt, its cost reservation and one AI execution record on DEV.

## Version 1.1 (owner instruction, 24 December 2026)
- No overall coverage minimum; the score is shown with its coverage. Vlad: 68% on 63.65%.
  None of 27 retained public listings could reach the earlier 80%.
- The 70% category minimum stays: without it Photos would read 100% from a photo count alone.
- Applicability lists and standard review-request and photo drafts are in the configuration.
- Official category identifiers are recorded when the source returns them. Vlad's has none.

## Open decisions for the owner
1. Keyword category: 20% is earned by Greplio's own search research, not by the owner.
2. Proposed thresholds with no external authority: recency 90/180 days, rating prior 4.0 with
   weight 10, competitor radius 10 km, 70% category coverage.

## Not done
- Independent review.
- Dynamic report, dashboard and monthly-history integration (excluded until approval).
- Photo content analysis; connected-profile validation against a real connected account.
- Persisting score records in ReportSnapshot (JSON evidence only until approval).

## Identity classification (brief, section 11)
Upper West Handyman & Repair was `internal_self` in the 20 December report (same-category
proximity rule) and is `independent` in the 23 December report used here. The rule
`CompetitorIntelligenceService::ownershipOf` was not changed in this package.

## Standard 1.2 (24 December 2026, proposed) — FINAL-CANDIDATE-02.1

Supersedes the 1.0/1.1 rules above where they differ. Source of truth: `config/profile_score.php`.

| ID | Rule | Test / proof |
| --- | --- | --- |
| PS-11 | `keywords.intents_identified` removed; remaining keyword weights scaled by 1.25 (31.25 / 37.5 / 18.75 / 12.5). Greplio research never earns points. | `test_audit_research_never_changes_a_score` |
| PS-12 | Without owner-confirmed offerings, `keywords.intent_mapping`, `keywords.website_relevance` and `description.offerings` are UNKNOWN. An unresolved second listing leaves `contact.identity` UNKNOWN. A website 24-hour mention is not a confirmed schedule. | `test_unconfirmed_offerings_stay_unknown_even_if_ai_scored_them` |
| PS-13 | Overall coverage below 50% shows the number as preliminary. Category threshold lowered from 70% to 50% (implementation decision, for owner approval). | `test_low_coverage_is_preliminary_and_no_evidence_gives_no_score` |
| PS-14 | Under 100% coverage, 80 and above reads "Good so far", never "Excellent". | `test_incomplete_high_scores_are_never_excellent` |
| PS-15 | Continuous exceptions: review count, rating, reply coverage, service coverage; recency is stepped. No reviews: recency and reply checks do not apply. | specification page |
| PS-16 | Benchmarks exclude the audited business (domain, name), related addresses, repeats and unidentified listings. | `test_possible_duplicates_are_excluded_from_the_benchmark` |
| PS-17 | Up to three opportunities, from verified observations, ordered by weight x customer value x points not earned (unverified gap 0.25). | `test_opportunities_follow_each_business_evidence` |

Note: on the 27 retained public listings, fixed rules alone reach at most 32.9% coverage, so most public scores are preliminary until the qualitative review or owner confirmation is added.
