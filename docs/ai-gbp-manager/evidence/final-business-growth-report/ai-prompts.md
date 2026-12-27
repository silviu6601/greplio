# AI prompts used by the Business Growth Report

Versions proposed for activation are the ones listed. All report prompts are drafts until the owner approves them; an approved (active) version takes precedence at run time. Prompt identifiers are those of the DEV Admin AI Brain, 25 December 2026. keyword_classification keeps its execution records in the existing keyword pipeline, not against the prompt.

| Task key | Version that runs | Status | Model | Recorded runs | Successful | Rows rejected by validation |
|---|---|---|---|---|---|---|
| keyword_classification | 11 (prompt 113) | active | feature default | 0 | 0 | 0 |
| growth_keyword_discovery_v1 | 2 (prompt 181) | draft | deepseek-flash | 1 | 1 | 0 |
| profile_assessment_service_entry_v4 | 1 (prompt 180) | draft | deepseek-flash | 114 | 114 | 0 |
| profile_assessment_identity_v2 | 1 (prompt 156) | draft | deepseek-flash | 16 | 16 | 0 |
| profile_assessment_categories_v2 | 1 (prompt 157) | draft | deepseek-flash | 16 | 16 | 0 |
| profile_assessment_service_opportunities_v2 | 1 (prompt 158) | draft | deepseek-flash | 16 | 16 | 10 |
| profile_assessment_products_v2 | none yet | - | - | 0 | 0 | 0 |
| profile_assessment_search_intent_v2 | 1 (prompt 159) | draft | deepseek-flash | 28 | 28 | 2 |
| profile_assessment_description_v2 | 1 (prompt 160) | draft | deepseek-flash | 20 | 20 | 0 |
| profile_assessment_reviews_v2 | 1 (prompt 161) | draft | deepseek-flash | 16 | 16 | 6 |
| profile_assessment_contact_v2 | 1 (prompt 162) | draft | deepseek-flash | 16 | 16 | 0 |
| profile_assessment_location_v2 | 1 (prompt 163) | draft | deepseek-flash | 16 | 16 | 0 |
| profile_assessment_hours_v2 | 1 (prompt 164) | draft | deepseek-flash | 16 | 16 | 3 |
| profile_assessment_photos_v2 | 1 (prompt 165) | draft | deepseek-flash | 16 | 16 | 0 |
| profile_assessment_posts_v2 | 1 (prompt 174) | draft | deepseek-flash | 6 | 6 | 0 |
| profile_assessment_website_v2 | 1 (prompt 166) | draft | deepseek-flash | 16 | 16 | 0 |
| profile_assessment_actions_v2 | 1 (prompt 167) | draft | deepseek-flash | 16 | 16 | 0 |
| profile_assessment_attributes_v2 | 1 (prompt 168) | draft | deepseek-flash | 16 | 16 | 2 |
| profile_assessment_social_v2 | 1 (prompt 169) | draft | deepseek-flash | 16 | 16 | 0 |
| profile_assessment_integrity_v2 | 1 (prompt 170) | draft | deepseek-flash | 16 | 16 | 1 |
| profile_assessment_industry_v2 | 1 (prompt 171) | draft | deepseek-flash | 16 | 16 | 0 |
| profile_assessment_growth_v2 | 1 (prompt 172) | draft | deepseek-flash | 16 | 16 | 2 |
| profile_assessment_deliverables_v2 | 1 (prompt 175) | draft | deepseek-flash | 24 | 24 | 2 |
| profile_assessment_headline_v2 | 1 (prompt 173) | draft | deepseek-flash | 16 | 16 | 0 |

## Evaluation evidence for the approval decision

| Prompt | Evidence | Weakness to weigh |
|---|---|---|
| `profile_assessment_service_entry_v4` (180) | 70 of 70 labeled entries (`scripts/verify-service-entries.php`); live injection evaluation 8 of 8 | Labels were written by the developer, not an independent person |
| `growth_keyword_discovery_v1` v2 (181) | Injection evaluation produced no injected output; validation and demand checks filter its rows | One recorded run. It has not yet produced searches for any of the nine retained reports, which needs demand data |
| `profile_assessment_*_v2` tasks (156–175) | Run records above; rows failing validation are rejected; the findings shown in the nine reports were reviewed by reviewer agents | Judged on nine or ten businesses; no labeled test set. Repeating a task can change a judgment and so a score |
| `keyword_classification` v11 (113) | Already active; outside this approval | No execution records against the prompt |

Proposed for activation: prompts 156–175 (those listed above), 180 and 181. Nothing is activated until the owner says so. A test (`GrowthReportTest`, approved prompt version) shows an active version runs even when a newer draft exists.
