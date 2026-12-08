# Greplio — Provider Integration Inventory

All credentials are referenced by variable name only; values are never exposed.

## Google Business Profile / bundle.social

- Purpose: GBP OAuth, token ownership, profile read, profile writes (gated).
- Config: `services.bundle_social` (`BUNDLE_SOCIAL_API_KEY`,
  `BUNDLE_SOCIAL_BASE_URL`, `BUNDLE_SOCIAL_ENABLED`, `BUNDLE_SOCIAL_REDIRECT_URL`,
  `BUNDLE_SOCIAL_TEAM_ID`, `BUNDLE_SOCIAL_WEBHOOK_SECRET`).
- Client: `app/Services/GoogleBusiness/BundleSocialClient.php`. Base
  `<base>/api/v1/`, header `x-api-key`.
- Endpoints used (verified against bundle.social docs):
  - `POST team/`
  - `POST social-account/connect`
  - `GET social-account/by-type?teamId&type=GOOGLE_BUSINESS`
  - `POST social-account/set-channel`
  - `GET misc/google-business/location` and category/attribute/service/media/
    search-keyword/place-action-link reads.
  - `PATCH misc/google-business/location` (+ hours/attributes/service-list) writes.
- Consumers: customer onboarding (`GoogleBusinessConnectionService`), connected
  Growth Audit (`FreeAuditConnectionService`, `ConnectedFreeAuditService`),
  profile optimization read/write (`GoogleProfileReadService`,
  `ProfileChangeExecutionService`).
- Gaps: bundle.social webhooks are NOT required (per product rule); no live
  authorized write has been exercised. Read-only in DEV.

## Google Maps / Places

- Purpose: public business selection autocomplete.
- Config: `services.google.maps_browser_key` (`GOOGLE_MAPS_BROWSER_KEY`),
  `places_api_key` (`GOOGLE_PLACES_API_KEY`).
- Consumers: `PublicProspectAnalysis` (browser autocomplete only).
- Gap: `GOOGLE_PLACES_API_KEY` exists but the server-side discovery uses
  DataForSEO, not the Places API. The autocomplete selection is recorded as
  provenance, not used for server identity resolution.

## DataForSEO

- Purpose: business info, listings search, Maps SERP, keyword ideas, location
  resolution.
- Config: `services.dataforseo` (`DATAFORSEO_LOGIN`, `DATAFORSEO_PASSWORD`,
  `DATAFORSEO_BASE_URL`, `DATAFORSEO_PINGBACK_BASE_URL`).
- Client: `app/Services/DataForSeo/DataForSeoClient.php`.
- Endpoints used:
  - `POST v3/business_data/google/my_business_info/live`
  - `POST v3/business_data/business_listings/search/live`
  - `POST v3/serp/google/maps/live/advanced`
  - `POST v3/dataforseo_labs/google/keyword_ideas/live`
  - `GET v3/serp/google/locations`, `GET v3/dataforseo_labs/locations_and_languages`
- Consumers: `PublicProspectDiscoveryService`, `GeographicRankingScanService`,
  `SearchIntelligenceService`.
- Cost model: business_info live $0.0054, maps live $0.002 (configured
  estimates). See `services.dataforseo`.
- Actual spend: `provider_cost_events` = $27.98 across 994 events (matches
  `prospect_usage_days` spent).
- Gaps: no per-call provider-confirmed cost is captured for DataForSEO
  (settled at worst-case reservation, `cost_type=provider_reported` only where
  actual cost supplied).

## OpenAI

- Purpose: AI Brain research provider (web-search grounding), optional generation.
- Config: `services.ai_brain.providers.openai` (`GREPLIO_OPENAI_API_KEY`,
  `OPENAI_API_KEY`), Responses protocol, web-search tooling, JSON schema.
- Pricing: configured estimate $8 input / $40 output per 1M.

## DeepSeek

- Purpose: AI Brain generation and evaluation provider (default).
- Config: `services.ai_brain.providers.deepseek` (`DEEPSEEK_API_KEY`,
  `DEEPSEEK_BASE_URL`, `DEEPSEEK_MODEL`), Responses + chat-completions.
- Pricing: verified published peak $0.30 input / $1.20 output per 1M.
- Note: DeepSeek has no native JSON schema; `AiProviderRouter` injects the schema
  into the prompt and validates the envelope.

## Stripe / Paddle / Lemon Squeezy / Creem / Polar

- Purpose: SaaSykit payments. Stripe is the intended $99 checkout.
- Config: `services.stripe` etc. In DEV, Stripe `STRIPE_SECRET_KEY`,
  `STRIPE_PUBLISHABLE_KEY`, `STRIPE_WEBHOOK_SIGNING_SECRET` are empty.
- Consumers: `PaymentProviders/*`, webhook routes in `routes/api.php`.
- Gap: no plan/product/price configured; checkout not exercised.

## SMS / email / CRM

- Twilio (`TWILIO_SID/TOKEN/FROM`) exists for SaaSykit SMS verification only.
- No Greplio review-request SMS/email/CRM integration is implemented (deferred).
- ntfy keys (`GREPLIO_NTFY_*`) are obsolete; no code references them.

## Other legacy provider config (unused)

`GREPLIO_*` keys reference removed location SEO, content manager, review reply,
risk triage, reportability, customer-issue, review-sync and auto-run subsystems.
None are referenced by active code. See COST-AND-OPERATIONS.md.
