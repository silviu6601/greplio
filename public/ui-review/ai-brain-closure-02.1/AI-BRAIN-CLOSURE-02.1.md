# AI-BRAIN-CLOSURE-02.1 — independent work completed

DEV only. Not an independent acceptance. All checks below were run or inspected on 30 December 2026
(Europe/Bucharest) on the current branch. Runtime AI routing stays DeepSeek V4.1 Flash.

## 1. Cost accounting corrected

The USD 120.97 "historical spend" was inflated by USD 64.91 of worst-case reservations recorded as
actual cost for failed requests that returned no usage. The ledger is now split into:

| Kind | Basis | Meaning |
|---|---|---|
| Actual provider-confirmed | `provider_confirmed_cost_usd` | Reserved for a confirmed provider figure |
| Calculated from measured tokens | `estimated_from_usage_tokens` | Usage returned by the provider |
| Estimated (successful, no usage) | `worst_case_missing_usage` | Billed success with no usage returned |
| Maximum possible | `worst_case_reservation` | Pre-flight reservation only |
| Rejected, not billed | `rejected_not_billed` | Provider refused before work |
| Not sent | `not_sent` | Configuration or policy stop before send |
| Failed, cost unknown | `failed_no_usage_unknown` | Paid failure with no usage; zero actual |

`BudgetGuard::settleFailure` no longer adds a hypothetical worst-case figure to `research_cost_total`
or `estimated_cost_usd`. Migration `2026_12_30_000001_correct_ai_cost_accounting` reclassified the 708
affected reservations and reconciled every module's `research_cost_total` to actual research spend
(settled research usage + legacy research runs). Total recorded expenditure fell from USD 120.98 to
USD 56.07; the USD 64.91 is now "unknown", not "spent".

## 2. Five intelligence modules — effective status

| Module | Limit | Actual research spend | Status after correction |
|---|---|---|---|
| `business_manager` | 1.00 | 0.3002 | Eligible again (was inflated by USD 1.05 of failures) |
| `scoring_intelligence` | 5.00 | 0.8011 | Eligible again (was inflated by USD 5.20 of failures) |
| `policy_guard` | 0.50 | 0.6617 | Still over by genuine usage — owner decision on limit |
| `local_ranking` | 0.50 | 0.00 | Missing research prompt — draft prepared, not activated |
| `competitor_intelligence` | 0.50 | 0.00 | Missing research prompt — draft prepared, not activated |

Correction also exposed `ui_ux_accessibility`: actual research spend USD 20.36 against a USD 0.50
limit. Its total was previously undercounted, so it was not in the five-module list. It is a genuine
limit decision, not an accounting bug.

For `local_ranking` and `competitor_intelligence`, migration
`2026_12_30_000002_register_research_prompt_drafts` created `research` prompt drafts (version 1,
status `draft`, inactive) using the exact template already active on the other 16 research modules.
They are ready for owner approval and will not run until approved.

## 3. Execution history — root cause fixed

The gap was architectural: successful provider calls were only written to `AiExecution` when each
caller remembered to, and the central safety net (`AiRunContext::flush`) only recovered failures.
`AiProviderRouter::run` now records measured usage on every answered attempt, and `AiRunContext::flush`
now writes a history row for every unclaimed success and failure. Post and article drafts now appear
in AI History without scattered per-caller logging. Existing callers that already record are unchanged
(the `AiExecution` snapshot still claims their attempts, so no duplicates).

## 4. OC-06 repeated on DeepSeek Flash

`closure/oc06-deepseek.json` (78 advice runs, 12 reply runs, USD 0.0291 total). The knowledge arms are:

| Arm | Automatic pass |
|---|---|
| A · no knowledge | 23/26 |
| B · approved knowledge | 23/26 |
| C · candidate knowledge | 24/26 |

The remaining advice failures are the same pre-existing case (inappropriate-category ordering, and one
trend-is-not-cause wording) across arms. B and C still do not clearly separate, consistent with the
earlier OpenAI run. Candidate knowledge was not activated.

Reply drafts passed 8/12. The four failures are language checks: the evaluation pins `language` to
American English, so the model correctly answers in English for Romanian and Spanish reviews. This is a
real finding — reply language must be driven by the detected review language in production — not a
knowledge-quality failure.

## 5. Knowledge proposals — prioritized review queue

30 proposals are `proposed` (plus 9 `evaluated`, 1 `active`). Nothing was activated. Grouped by priority:

| Priority | Feature | Proposals | Why it matters now |
|---|---|---|---|
| 1 | `review_replies` | 2 | Reply quality for the R4 reputation path |
| 1 | `business_manager`, `policy_guard` | 3 | Grounds recommendations and policy checks for GROWTH-04 |
| 1 | `local_search` | 1 | Measured-visibility rules feed keyword/ranking intelligence |
| 1 | `profile_optimisation` | 7 | Field-level accuracy for prepared improvements |
| 2 | `prospect_intelligence` | 6 | Public-audit correctness (mostly GoogleLocations restrictions) |
| 2 | `reputation`, `content`, `competitors`, `visuals` | 4 | Reputation and content drafting |
| 3 | `reporting`, `onboarding`, `ui_ux_accessibility`, `communication_engagement`, `review_growth` | 5 | Later release polish |
| 3 | `category_intelligence`, `service_intelligence`, `product_intelligence`, `scoring_intelligence` | 5 | Future packages |

Each proposal carries its research run, source references and rationale. Active knowledge versions are
all version 1, so every proposal is a candidate improvement, not a duplicate. The queue is reviewable on
the admin AI Brain screen; activation requires the owner.

## 6. Scheduler verified

`ai-brain:dispatch-research` runs hourly (`withoutOverlapping`, `onOneServer`) and now skips a failed or
over-limit module without stopping the others. Due modules are queued (`trigger=scheduled`); the paid call
happens only in `RunAiResearchJob`. Manual dispatch is recorded separately (`trigger=manual`). The fix
from `272032c7` is present and covered by `AiBrainResearchLifecycleTest`. No new manual dispatch was run.

## 7. Review identity mapping — not interchangeable

DataForSEO `business_data/google/reviews` returns `review_id` (a DataForSEO-stable dedupe key for public
evidence), not a Google review id. bundle.social's reply endpoint needs its own review id from
`listGoogleReviews` (stored as `provider_review_id`), or the Google `externalReviewId`. A reply can only
be targeted through the authorized bundle.social import, never through a DataForSEO review id. Public
DataForSEO reviews remain evidence for themes/audits; they cannot publish replies.

## 8. Unattended Business Twin run

Not yet due: first unattended daily run is 31 December 2026 05:22 Europe/Bucharest. As of 30 December
20:48 the latest Twin runs are manual. No manual run was substituted.

## 9. Owner decisions required

1. Approve or adjust the `policy_guard` (0.66/0.50) and `ui_ux_accessibility` (20.36/0.50) research cost
   limits, or approve the recorded spend.
2. Approve the prepared `research` prompt drafts for `local_ranking` and `competitor_intelligence`.
3. Approve activation of specific knowledge proposals after independent evaluation.
4. DeepSeek written processor terms / opt-out and data-processing location (blocks production launch, not
   DEV testing); bundle.social DPA and imported-review deletion.
5. Reply language handling in production (drive `language` from detected review language).
6. Retention: listing name/address after disconnect, reviewer-name retention, recommendation retention.

## 10. GROWTH-04 dependency matrix

| G4 requirement | Depends on | Independently executable now |
|---|---|---|
| G4-00 auto research for connected business | BusinessIntelligenceContext + scheduler (present) | Yes |
| G4-01 declined-service filtering | BusinessTwin owner projection (present) | Yes |
| G4-02 suggested/website service as question | Candidate-offering rules (present) | Yes |
| G4-03 Google search terms | Google search_intelligence feed | Partly (needs terms data) |
| G4-04 unchanged fingerprint no re-purchase | Purchase ledger dedupe (present) | Yes |
| G4-05 new owner answer used | Twin change detection (present) | Yes |
| G4-06 irrelevant search rejection | SearchQuality + aliases | Yes |
| G4-07 provider failure message | Existing error path | Yes |
| G4-08 tenant isolation | Existing scoping | Yes |
| G4-09 signed-in DEV 1440/390 | DEV access | Yes |
| G4-10 private-data processor refusal | AiTaskResolver PRIVATE_DATA | Yes |

Keyword Research (G4) does not depend on review reply publication, live reviews, or the unattended Twin
run. The only true prerequisite is a connected business and DataForSEO spend approval for one test
location. Competitor Intelligence shares G4-00/G4-01/G4-06/G4-08/G4-09. Review reply publication
separately needs a connected business with reviews and bundle.social identifiers.

Proposed revised gate: allow GROWTH-04 slice 1 (automatic research start + declined-service safety +
dedupe) to begin on DEV after (a) the accounting correction here is reviewed and (b) owner approves
DataForSEO spend for one QA location, without waiting for the unattended Twin run or a live-review
business. The existing BUSINESS-TWIN-03.3 acceptance stays in force for production.
