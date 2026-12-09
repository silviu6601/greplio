# Rule to action mapping

Date: 2026-12-09.

A triggered deterministic rule produces a structured finding with a
`customer_message` and an `action_key`. The action key determines the workflow:
`request_information` actions (confirm/prepare) never modify the profile;
`profile_update` actions require provider capability plus specific customer
authorization. A detected issue never auto-authorizes a Google change.

## Implemented actions (BusinessActionRegistry)

| Rule(s) | Action key | Operation | Owner approval |
| --- | --- | --- | --- |
| public_primary_category_missing, public_primary_category_conflict | confirm_primary_category | request_information | customer confirmation |
| authorized_services_explicit_empty, authorized_service_descriptions_missing | confirm_services | request_information | customer confirmation |
| public_hours_missing, authorized_hours_public_conflict, public_hours_all_day_every_day | confirm_opening_hours | request_information | customer confirmation |
| public_description_missing, public_description_too_long, competitor_description_presence_low | confirm_business_description | request_information | customer confirmation |
| public_phone_missing | confirm_primary_phone | request_information | customer confirmation |
| public_website_missing, public_website_authorized_conflict, website_not_available, website_public_authorized_conflict | confirm_website | request_information | customer confirmation |
| public_wheelchair_attribute_unset, public_applicable_attributes_unset | confirm_attribute | request_information | customer confirmation |
| public_photo_count_zero, public_photo_count_limited | upload_business_photo | request_information | customer upload |
| public_logo_not_observed | upload_logo (planned) | request_information | customer upload |

Profile updates (after confirmation): `update_profile_description`,
`update_service_list`, `update_primary_category`, `update_regular_hours` and
related actions require `required_capability` and
`specific_customer_authorization`; they are the separately authorized execution
step, never an automatic consequence of a finding.

## Planned action keys (future milestones)

| Rule(s) | Action key | Status |
| --- | --- | --- |
| posts_none_returned, posts_latest_older_than_threshold | draft_google_post | planned (content intelligence milestone) |
| reviews_unanswered, reviews_count_zero, reviews_latest_older_than_threshold | draft_review_reply / review_growth_strategy | planned (reputation milestone) |
| geo_top_three_under_threshold, geo_valid_coverage_insufficient | local_ranking_strategy | planned (ranking milestone) |
| competitor_review_count_below_median | review_growth_strategy | planned |
| profile_changed_between_snapshots | review_profile_consistency | implemented (internal review) |

These planned keys must not be presented to customers as available until their
complete operational workflow is independently demonstrated.

## Evidence-backed recommendations

For every customer-facing recommendation the report requires actual supporting
evidence, current situation, business relevance, plain-English explanation,
proposed improvement, confirmation requirements and execution eligibility.
Deterministic findings provide the measured "current situation" and evidence
ids; AI groups overlapping findings and writes the plain-English explanation
without changing the measured facts.
