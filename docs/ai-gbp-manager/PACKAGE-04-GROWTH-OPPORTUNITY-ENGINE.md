# Package 04 — Greplio AI Growth Opportunity Engine

Status: implemented, awaiting independent acceptance.

Branch: `refactor/ai-gbp-manager`. Starting revision:
`36f9a5bbcae92d013cde158daa097b2ca70da10b`.

## Scope

This package implements the integrated Growth Opportunity Engine: the remaining
04A/04B integration needed to feed the engine, the 04C opportunity generation
and prioritization workflow, and the essential 04D owner confirmation and
business memory. It also corrects the release-blocking mobile document overflow
identified during the Package 03C.4 independent investigation.

## Architecture

The engine preserves the existing logical architecture and does not introduce a
second intelligence registry:

- Business AI Manager and business memory remain `BusinessFact`,
  `BusinessAction`, `BusinessAiState`, `BusinessGrowthPlan` and the connected
  audit pipeline.
- Central Admin AI Brain remains the single prompt/provider/version/cost layer;
  the opportunity engine itself is deterministic and adds no AI calls.
- DataForSEO remains the market observation layer through
  `DataForSeoClient` and the existing keyword/ranking/competitor adapters.
- The new `GrowthOpportunityEngine` composes retained evidence; the future
  Action Engine (Package 05) and Results Engine (Package 06) read the persisted
  `GrowthOpportunity` rows and `GrowthOpportunityDecision` business memory.

## Reused evidence

The engine consumes evidence already produced by the audit pipeline:

- `search_demand` acquisition keywords, demand scopes and
  `service_keyword_intelligence` keyword-to-service mapping.
- `competitor_intelligence.gap_opportunities` (measured offering visibility
  gaps) and `unmeasured_offerings` (confirmed but unmeasured services).
- `service_inventory` confirmed and candidate offerings with evidence provenance.
- Existing deterministic profile `opportunities`.
- `source_comparison` for profile/public inconsistency facts.

## Opportunity types

`weak_visibility`, `competitor_gap`, `measurement_needed`,
`unconfirmed_service`, `profile_improvement`, `website_gap`,
`monitor_strength`, `information_inconsistency`, plus reserved
`category_opportunity`, `attribute_gap`, `seasonal_demand` and
`content_opportunity` for later packages.

## Scoring model

All factors are normalized to 0-100 and combined by weighted average. Missing
factors are excluded from the denominator and recorded, and they lower
confidence rather than being silently zeroed.

| Factor | Weight |
| --- | --- |
| Business relevance | 25% |
| Local search demand | 20% |
| Commercial intent | 20% |
| Potential job value | 15% |
| Visibility gap | 10% |
| Action feasibility | 10% |

Priority thresholds: high >= 80, medium 60-79, low < 60. These are internal
prioritization weights, not Google ranking factors, and are configurable through
`services.prospect_intelligence` (e.g. `demand_score_cap` and
`decision_follow_up_days`).

## Eligibility rules

Hard rules run independently of score: confirmed-unavailable services are
suppressed; unknown services require confirmation before representation;
unconfirmed services without demand evidence are suppressed; declined services
are not suggested again; already-listed services produce improvement or
measurement opportunities rather than duplicates.

## Owner confirmation and business memory

Decisions support Yes (24/7), Yes (business hours), No, Unsure and Ask me later.
They are persisted in `growth_opportunity_decisions`, scoped by connected
account and stable business identity, and survive refresh, logout and recurring
runs. Confirmed services are remembered; declined services are not re-suggested;
Ask-later decisions respect a configured follow-up period.

## DataForSEO endpoints used

The engine adds no new provider endpoints. Existing adapters remain the source
of genuine market evidence:

- `dataforseo_labs/google/keyword_ideas/live` — country-scoped keyword discovery.
- `dataforseo_labs/google/keyword_suggestions/live` — long-tail suggestions.
- `dataforseo_labs/google/related_keywords/live` — related searches.
- `keywords_data/google_ads/search_volume/live` — city-level Google Ads demand.
- `serp/google/maps/live/advanced` — coordinate visibility measurements.
- `business_data/google/my_business_info/live` — public profile evidence.

Country and city demand are labelled separately and never presented as Google
Maps impressions or neighborhood demand.

## Mobile layout correction

Root causes were grid tracks sizing to item max-content and long unbreakable
content in the Business Overview and competitor sections. Fixed by constraining
grid tracks (`grid-cols-1`), clipping the report article horizontally, and
wrapping the heatmap table in a scroll region. Verified at 320/360/390/768/1440
px for the previously overflowing businesses.

## Recurring opportunity lifecycle

`GrowthOpportunity` rows use a stable `(business_key, opportunity_key)` identity
and a lifecycle state (`detected`, `confirmed`, `declined`, `deferred`,
`resolved`, `superseded`), so repeated intelligence runs reevaluate rather than
duplicate opportunities. Recurring scans remain under existing budget controls;
this package does not activate unrestricted paid recurring scans.

## Future integration boundaries

- Action Engine: each opportunity carries `future_action`, `owner_involvement`
  and `success_measurement`; publication approval remains separate from service
  confirmation.
- Results Engine: `success_measurement` defines comparable re-measurement;
  visibility re-measurement reuses the existing coordinate scan configuration.

## Evidence

See the completion report for report URLs, standalone HTML, screenshots,
provider records, test results, independent evaluation and the downloadable
evidence archive.
