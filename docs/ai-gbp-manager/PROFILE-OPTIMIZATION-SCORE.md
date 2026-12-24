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

## Standard 1.3 (24 December 2026, proposed) — FINAL-CANDIDATE-02.1

Supersedes 1.2 where they differ. Reusable for any business and for the future AI Manager; nothing is specific to Vlad. Source of truth: `config/profile_score.php`.

### Eleven areas, weights and rationale
| Area | Weight | Rationale |
| --- | --- | --- |
| Categories | 15 | Decides which searches the listing can appear in |
| Contact and location | 15 | A customer must reach the right business |
| Reviews and reputation | 15 | Main trust signal when comparing |
| Services | 12 | Whether the business does the job |
| Keyword relevance | 10 | Match with real searches |
| Description | 10 | Quick decision support |
| Photos and videos | 7 | Visual evidence of work |
| Opening hours | 5 | Availability |
| Posts | 5 | Currency |
| Products | 3 | Only where a catalogue matters |
| Actions and attributes | 3 | Next step |

Weights are Greplio judgement, not Google weights.

### Services and products
Separate areas. Services: list exists 10, confirmed core 30, commercially relevant 20, names/descriptions 20, accuracy 15, compliance 5. Products: exists 10, coverage 25, names/descriptions 20, images 15, price/availability 15, purchase information 10, compliance 5. Google profile, website, owner-confirmed and search evidence stay separate; research never adds an offering. No product, price, stock or image is invented.

Applicability (`ProfileScoreEvidence::offers`): explicit `offering_type`, else category words: both, then no catalogue (restaurants, hotels and similar), then service, then product. Unrecognized categories stay UNKNOWN. NOT_APPLICABLE is excluded from score and coverage.

### Photos
Quantity 20 (against the median of 5+ comparable listings), recency 20, variety 20, visual quality 15, authenticity and relevance 15, logo and cover 10. Recency: 0-30 days 100%, 31-60 80%, 61-90 60%, 91-180 30%, older 0%; unknown without owner upload dates; customer photos never count. `ProfilePhotoAssessor` sends the images to DeepSeek Flash (inactive draft prompt `profile_photo_assessment`); the model labels each image and fixed rules derive states. It judges appearance, not provenance; sample size is shown. Images are not stored or republished. Google Maps content terms for automated image review need an owner/legal check before production; connected media is the proper production source.

### Posts
Recency 25 (0-14 days 100%, 15-30 80%, 31-60 60%, 61-90 30%, older 0%), 90-day activity 20 (target 3), consistency 15 (three 30-day periods), relevance 20, quality 10, next step 10. Relevance and quality need a content review, which is not built yet: they stay UNKNOWN. An empty public response is UNKNOWN; an empty connected list is FAIL. Public posts are samples. Targets are Greplio maintenance standards; seasonal adaptation is not automated.

### Source-to-field capability matrix
Published at `public/design-final-candidate-02-1-vlad-growth-report/capability-matrix.html` (source in the build script). Public posts and listing fields come from DataForSEO `my_business_updates` and `my_business_info`; photo author credit from Places Details; dates and categories of media need the connected Business Profile media API. The reviewed location resource documents no product catalogue field.

### Evidence verification and monthly reassessment
Every state cites a source and observation date. Each month: re-read listing, reviews, photos, posts; review new images; keep the earlier result; report only measured changes with the standard version. A change of standard is not progress. Scheduling and persistence are not built.

Presentation: five-column table, rows numbered in displayed order inside "Evaluated element"; see the report layout rules in `AUDIT-UX-RESET.md`.

## Standard 1.4 (proposed): assessment catalogue

See `BUSINESS-PROFILE-ASSESSMENT-STANDARD.md`. Parent weights are unchanged from 1.3; the 19 areas subdivide them. It asks for more owner-confirmed evidence, so public coverage falls (Vlad 56% at 1.3, 45% at 1.4; 67% becomes 66%, preliminary). That is a change of standard, not of the business.

## Standard 1.5 rules for the public report (FINAL-CANDIDATE-02.3, proposed)

- The public score counts only publicly observable checks. Show public coverage and full-assessment availability beside it.
- The connected score is reported only for a genuine connected profile.
- One observation is deducted once. An area judged only on a narrower public question is never "Excellent".
- Full rules and registry: BUSINESS-PROFILE-ASSESSMENT-STANDARD.md.

## Standard 1.6 rules (FINAL-CANDIDATE-02.3.1, proposed)

- Coverage is weighted by importance and is labelled so; the raw count of public checks with a result is shown beside it.
- A partly verified area is never shown as 100%; it reads "Good so far". An unresolved phone difference reads "Needs confirmation" and is not scored.
- A different website number is not proof of an error. Reply quality requires observed replies. A business that travels to customers is not asked to publish a street address.
- Listing images from Google Maps Platform are not downloaded or analysed (terms 3.2.3).
