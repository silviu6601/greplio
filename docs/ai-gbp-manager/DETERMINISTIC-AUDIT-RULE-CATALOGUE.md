# Deterministic audit rule catalogue

Status: versioned catalogue. The implemented subset lives in
`app/Services/ProfileAudit/DeterministicAuditRuleRegistry.php` and is executed
only by `DeterministicAuditEvaluator`. Planned rules are research-approved
inventory, not shipped capability.

Rule version: `profile_audit.rules_version` (currently `2026.12.09.1`).

Date: 2026-12-09.

## Integration and evidence states

The evaluator is wired into `ComprehensiveProfileAuditService`: the normal
public and connected report path assembles a canonical evidence graph, runs
every active rule and appends `deterministic_findings` with original evidence
references. Canonical evidence states live once in `App\Constants\EvidenceState`
(`observed`, `confirmed_empty`, `explicit_zero`, `unknown`, `retrieval_failed`,
`unsupported`, `not_applicable`, `contradictory`,
`needs_owner_confirmation`). Producers assign the state with source-specific
semantics; the evaluator never infers a state from a raw value.

Content freshness thresholds are configurable opportunities, not universal
quotas. The seed defaults are 30 days for recent posts and recent reviews, and
they can be adjusted per rule through the Admin AI Brain override mechanism
(`DeterministicRuleOverrides` + `php artisan greplio:audit-rule-override`).

## Owner field-value rules (2026-12-09)

The owner-supplied live response added four deterministic rules that extract
value from already-returned JSON without new paid requests:

| Rule | Evaluator | Evidence requirement | Trigger |
| --- | --- | --- | --- |
| services_duplicate_titles | duplicates | profile.services[].title | has_duplicates |
| services_missing_descriptions | count_compare | profile.services_missing_description | > 0 |
| service_price_currency_inconsistent | boolean | profile.services.currency_inconsistent | true |
| rating_distribution_reconciles | boolean | profile.rating.distribution_reconciles | false |

`rating.distribution_reconciles` is computed deterministically by summing
`rating_distribution` and comparing it with `rating.votes_count`.

## Classification taxonomy

- `official_google_requirement` — Google requires the item.
- `official_google_recommendation` — Google recommends the item.
- `confirmed_technical_defect` — a measurable, deterministic break.
- `greplio_best_practice` — Greplio operating guidance, not a Google ranking factor.
- `competitive_opportunity` — a defensible, measurable improvement.
- `ai_semantic_suggestion` — requires semantic interpretation (AI stage).
- `data_quality_issue` — provider/evidence quality problem, not a profile defect.

`contradictory` and `needs_owner_confirmation` are evidence states, not rule
classifications; a finding that needs owner input is classified as a
`competitive_opportunity` or `data_quality_issue` and its evidence state conveys
the confirmation need.

No arbitrary photo, review, post or service threshold is presented as an
official Google ranking requirement, and correlation is never presented as
causation.

## Implemented evaluators

`empty`, `boolean`, `numeric_compare`, `count_compare`, `newest_age_days`,
`duplicates`, `coverage_percent`, `field_change`. These are bounded and safe;
rule definitions contain no executable code.

## Business identity

| Rule | Evaluator | Evidence requirement | Trigger | Classification | Severity |
| --- | --- | --- | --- | --- | --- |
| public_business_name_missing | empty | public.business_name | empty | confirmed_technical_defect | critical |
| public_address_missing | empty | public.address | empty | confirmed_technical_defect | high |
| public_primary_category_missing | empty | public.category | empty | official_google_requirement | critical |
| public_primary_category_conflict | field_change | authorized + public category | changed | contradictory | high |
| public_website_authorized_conflict | field_change | authorized + public website | changed | contradictory | high |

## Profile completeness

| Rule | Evaluator | Evidence requirement | Trigger | Classification | Severity |
| --- | --- | --- | --- | --- | --- |
| public_description_missing | empty | public.description | empty | greplio_best_practice | medium |
| public_description_too_long | numeric_compare | public.description_length | > 750 | official_google_recommendation | medium |
| public_website_missing | empty | public.website | empty | greplio_best_practice | high |
| public_phone_missing | empty | public.phone | empty | greplio_best_practice | high |

## Categories

| Rule | Evaluator | Evidence requirement | Trigger | Classification | Severity |
| --- | --- | --- | --- | --- | --- |
| public_duplicate_category_ids | duplicates | public.category_ids | has_duplicates | data_quality_issue | medium |
| public_additional_categories_missing | count_compare | public.additional_categories | == 0 | competitive_opportunity | low |

## Services and products

| Rule | Evaluator | Evidence requirement | Trigger | Classification | Severity |
| --- | --- | --- | --- | --- | --- |
| authorized_services_explicit_empty | empty | authorized.service_items | empty | competitive_opportunity | medium |
| authorized_service_descriptions_missing | count_compare | authorized.service_descriptions | == 0 | competitive_opportunity | low |

## Attributes and accessibility

| Rule | Evaluator | Evidence requirement | Trigger | Classification | Severity |
| --- | --- | --- | --- | --- | --- |
| public_wheelchair_attribute_unset | empty | public.wheelchair_accessible | empty | needs_owner_confirmation | medium |
| public_applicable_attributes_unset | count_compare | public.available_attributes | == 0 | needs_owner_confirmation | low |

## Opening hours

| Rule | Evaluator | Evidence requirement | Trigger | Classification | Severity |
| --- | --- | --- | --- | --- | --- |
| public_hours_missing | empty | public.work_hours | empty | greplio_best_practice | medium |
| authorized_hours_public_conflict | field_change | authorized + public hours | changed | contradictory | medium |
| public_hours_all_day_every_day | boolean | public.hours_all_day_every_day | true | needs_owner_confirmation | high |

## Photos and media

| Rule | Evaluator | Evidence requirement | Trigger | Classification | Severity |
| --- | --- | --- | --- | --- | --- |
| public_photo_count_zero | numeric_compare | public.total_photos | == 0 | greplio_best_practice | medium |
| public_photo_count_limited | numeric_compare | public.total_photos | <= 10 | competitive_opportunity | low |
| public_logo_not_observed | empty | public.logo | empty | greplio_best_practice | low |

## Google posts

| Rule | Evaluator | Evidence requirement | Trigger | Classification | Severity |
| --- | --- | --- | --- | --- | --- |
| posts_none_returned | count_compare | posts | == 0 | competitive_opportunity | low |
| posts_latest_older_than_threshold | newest_age_days | posts[].timestamp | > 90 days | competitive_opportunity | low |
| posts_duplicate_text | duplicates | posts[].post_text | has_duplicates | data_quality_issue | low |

## Reviews and reputation

| Rule | Evaluator | Evidence requirement | Trigger | Classification | Severity |
| --- | --- | --- | --- | --- | --- |
| reviews_count_zero | numeric_compare | public.rating.votes_count | == 0 | competitive_opportunity | medium |
| reviews_latest_older_than_threshold | newest_age_days | reviews[].timestamp | > 180 days | competitive_opportunity | low |
| reviews_unanswered | count_compare | reviews_unanswered | > 0 | greplio_best_practice | medium |
| reviews_duplicate_ids | duplicates | reviews[].review_id | has_duplicates | data_quality_issue | medium |

## Website health

| Rule | Evaluator | Evidence requirement | Trigger | Classification | Severity |
| --- | --- | --- | --- | --- | --- |
| website_not_available | boolean | website.available | false | confirmed_technical_defect | high |
| website_public_authorized_conflict | field_change | authorized/public website_domain | changed | contradictory | high |

## Keyword demand

| Rule | Evaluator | Evidence requirement | Trigger | Classification | Severity |
| --- | --- | --- | --- | --- | --- |
| keyword_demand_unavailable | boolean | keywords.demand_unavailable | true | data_quality_issue | low |
| keyword_demand_declined | field_change | snapshot search_volume | decreased | data_quality_issue | low |

## Geographic visibility

| Rule | Evaluator | Evidence requirement | Trigger | Classification | Severity |
| --- | --- | --- | --- | --- | --- |
| geo_top_three_under_threshold | coverage_percent | rankings[].position | < 50% | competitive_opportunity | medium |
| geo_valid_coverage_insufficient | count_compare | rankings_valid | < 3 | data_quality_issue | low |

## Competitor comparison

| Rule | Evaluator | Evidence requirement | Trigger | Classification | Severity |
| --- | --- | --- | --- | --- | --- |
| competitor_review_count_below_median | numeric_compare | competitors.review_gap | < 0 | competitive_opportunity | medium |
| competitor_description_presence_low | numeric_compare | competitors.description_share | < 50% | competitive_opportunity | low |

## Profile change detection

| Rule | Evaluator | Evidence requirement | Trigger | Classification | Severity |
| --- | --- | --- | --- | --- | --- |
| profile_changed_between_snapshots | field_change | snapshot content_hash | changed | data_quality_issue | low |

## Planned rules (research-approved, not yet implemented)

These families are sequenced into later milestones and are not currently
shipped. They are listed to make the catalogue complete and reviewable; they
are never presented to customers as active checks.

Reviews: sampled owner-response rate, sampled response delay, review activity
trend, unanswered negative reviews, latest review older than threshold.

Posts: posting frequency within a sufficiently covered period, missing post
images/links, repeated post text across snapshots.

Hours: overnight opening hours, special hours present, more-hours category
coverage, public/authorized special-hours conflict.

Categories: primary category missing vs empty, public and authorized category
conflict, duplicate category identifiers across snapshots.

Media: primary image not observed, logo not observed, media association
category coverage.

Website: website availability, redirect chains, public/authorized website
conflict, on-page title/description presence (from instant pages).

Visibility: geographic top-10 coverage, valid measurement coverage, competitor
peer statistics, keyword demand changes.

Profile change: public profile field changes between snapshots.

## Evidence-state safeguards

Every rule declares its evidence and completeness requirements. A missing or
null provider field is `unknown`, never a confirmed defect. An explicit empty
value is `confirmed_empty`. A numeric zero is `explicit_zero`. Public absence
never proves authorized absence; a ten-review sample never establishes the
complete response rate; missing public accessibility attributes never prove
inaccessibility; a hidden service-area address is never automatically a problem.

## Scoring

Evidence coverage is reported separately from profile quality. Unknown fields
are not scored as zero profile quality, and related symptoms are not
double-penalized. There is no invented official Google optimization score.
