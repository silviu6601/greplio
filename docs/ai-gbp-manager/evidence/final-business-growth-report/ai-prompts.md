# AI prompts used by the Business Growth Report

DEV only. Production is unchanged and needs separate approval. Activated 27 December 2026 on the owner's authorization, through `php artisan ai:report-prompts` (audited in `ai_activation_events`). Rollback: `php artisan ai:report-prompts rollback <ids> --actor=<admin> --notes=<reason>` returns a version to draft and restores the version it replaced.

A rolled-back draft with no predecessor still runs on DEV, as any latest draft does. The instruction text of each assessment task is sent from `config/profile_assessment_ai.php`; only tasks with an added `guard` rule freeze that rule in the version.

## Active and recorded runs

| Task key | Version that runs | Status | Model | Recorded runs | Successful | Rows rejected by validation |
|---|---|---|---|---|---|---|
| keyword_classification | 11 (prompt 113) | active | feature default | 0 | 0 | 0 |
| growth_keyword_discovery_v1 | 3 (prompt 182) | active | deepseek-flash | 10 | 10 | 6 |
| profile_assessment_service_entry_v4 | 1 (prompt 180) | active | deepseek-flash | 114 | 114 | 0 |
| profile_assessment_identity_v2 | 1 (prompt 156) | active | deepseek-flash | 34 | 34 | 0 |
| profile_assessment_categories_v2 | 1 (prompt 157) | active | deepseek-flash | 34 | 34 | 0 |
| profile_assessment_service_opportunities_v2 | 1 (prompt 158) | active | deepseek-flash | 44 | 44 | 10 |
| profile_assessment_products_v2 | none yet | - | - | 0 | 0 | 0 |
| profile_assessment_search_intent_v2 | 1 (prompt 159) | active | deepseek-flash | 56 | 56 | 2 |
| profile_assessment_description_v2 | 1 (prompt 160) | active | deepseek-flash | 38 | 38 | 0 |
| profile_assessment_reviews_v2 | 1 (prompt 161) | active | deepseek-flash | 25 | 25 | 10 |
| profile_assessment_contact_v2 | 1 (prompt 162) | active | deepseek-flash | 34 | 34 | 1 |
| profile_assessment_location_v2 | 1 (prompt 163) | active | deepseek-flash | 34 | 34 | 0 |
| profile_assessment_hours_v2 | 2 (prompt 183) | active | deepseek-flash | 18 | 18 | 3 |
| profile_assessment_photos_v2 | 1 (prompt 165) | active | deepseek-flash | 34 | 34 | 5 |
| profile_assessment_posts_v2 | 2 (prompt 185) | active | deepseek-flash | 6 | 6 | 0 |
| profile_assessment_website_v2 | 1 (prompt 166) | active | deepseek-flash | 29 | 29 | 0 |
| profile_assessment_actions_v2 | 1 (prompt 167) | active | deepseek-flash | 34 | 34 | 0 |
| profile_assessment_attributes_v2 | 1 (prompt 168) | active | deepseek-flash | 34 | 34 | 2 |
| profile_assessment_social_v2 | 1 (prompt 169) | active | deepseek-flash | 34 | 34 | 0 |
| profile_assessment_integrity_v2 | 1 (prompt 170) | active | deepseek-flash | 34 | 34 | 1 |
| profile_assessment_industry_v2 | 1 (prompt 171) | active | deepseek-flash | 34 | 34 | 1 |
| profile_assessment_growth_v2 | 1 (prompt 172) | active | deepseek-flash | 35 | 35 | 2 |
| profile_assessment_deliverables_v2 | 1 (prompt 175) | active | deepseek-flash | 40 | 40 | 2 |
| profile_assessment_headline_v2 | 2 (prompt 184) | draft | deepseek-flash | 9 | 9 | 0 |

## Evaluation (independent agent reviewer, nine businesses; discovery on ten)

| Prompts | Result | Action |
|---|---|---|
| 156–163, 165, 167–172, 175 | Pass | Activated. 175 raw post for the handyman used the website phone number, which differs from the listing; customers do not see that raw text |
| 180 (typed service entry) | Earlier labeled test 70/70, injection 8/8 | Activated |
| 164 hours | Fail: wrong phone-number claim | Replaced by 183 (pass), activated. Tasks were also receiving older opening hours than the report shows; fixed |
| 166 website | Fail: passed sites it never read; missed a phone number in the footer | Activated with two fixed rules in code: no website text means no run; contact details on the page cannot be called missing |
| 173 headline | Fail twice (173, 184): claims about hours | Not activated. The task's output was never shown, since page headlines are written by rules; it no longer runs |
| 174 posts | Fail: repeated stock claims from an old post | Replaced by 185 (pass), activated |
| 181 keyword discovery | Booking-management, accessibility and internal-skill searches | Replaced by 182 (pass with notes), activated |

Notes on 182: dental specialist searches rest on the practice-wide website or the Google category, not the one office; "hotel with spa" rests on the listing description only; some weak or near-duplicate phrases remain. Measured demand and the duplicate filter still apply, and unconfirmed work is never counted against a business. 673 has almost no evidence, so only generic searches.

Tasks that receive website pages were rerun after they were given the pages the report uses; the reviewer's judgments were made before that rerun, apart from 183–185 and 166.

## Product intelligence (`profile_assessment_products_v2`)

It has no version because it has never run: the code returns "No product entries were available" and no listing among the nine returned product entries from public data. It is not implemented by another task. Product *searches* come from keyword discovery and products named on websites from service opportunities; assessment of a listing's product catalogue is **not complete** and the report says it could not be verified. It needs a connected Google profile or a source that returns products.
