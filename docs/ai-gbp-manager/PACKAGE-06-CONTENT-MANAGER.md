# Package 06 — AI Content and Local Marketing Manager

Date: 2026-12-19
Branch: `refactor/ai-gbp-manager`
Environment: DEV

## Scope

Package 06 completes the critical Package 05 Action Engine gaps and adds the
first operational AI Content Manager. It consumes verified business knowledge,
growth opportunities and keyword evidence to select useful content topics,
draft Google Business Profile posts, prepare offers and events from owner input,
generate substantive website article drafts, and request authentic media when
useful.

## Package 05 corrections completed

- `GrowthActionBridge` now requires the source opportunity to belong to the
  same tenant and location, to be active (not superseded), to be in
  `confirmed` lifecycle state, and — for an unconfirmed service opportunity —
  to have positive service-availability evidence.
- Owner service declines are read from `growth_opportunity_decisions` and block
  future preparation.
- Repeated preparation returns the existing pending action instead of creating
  a duplicate, and the idempotency check runs before the AI draft call.
- `ProfileExecutionAuthorizationService` now records the source opportunity
  snapshot and evidence fingerprint in its approval fingerprint and revalidates
  that the opportunity is still current before execution.
- `ServiceDescriptionDrafter` and `ProfileDescriptionDrafter` now read their
  generation instructions from the centralized AI Brain via
  `PromptRegistryService`; the hardcoded prompt constants were removed.

## Content Manager architecture

- `App\Services\ContentManager\ContentManagerService` owns topic selection,
  deterministic content history checks, approval/scheduling state and provider
  payload preparation.
- `App\Services\ContentManager\ContentDrafter` runs managed AI operations
  through the existing `AiProviderRouter`, `BudgetGuard` and
  `PromptRegistryService`.
- `App\Services\ContentManager\ContentPolicyGuard` deterministically rejects
  unsupported claims, invalid offer/event dates and instruction-like text
  before a draft reaches the owner.
- `App\Models\BusinessContentItem` persists immutable source links, content
  versions, approval hashes, scheduling and provider fields for every content
  item.
- `App\Filament\Dashboard\Pages\ContentManager` is the authenticated
  customer-facing Content Center at `locations/{location}/content`.

## AI Brain operations

- Feature: `content`
- `gbp_post_draft` — managed Google Business Profile post generation prompt.
- `website_article_draft` — managed substantive website article prompt.
- Feature: `profile_optimisation`
- `service_description_draft` — managed Google service description prompt.
- `business_description_draft` — managed business description prompt.

Changing the active managed prompt or model changes the actual outgoing
request. Deterministic policy checks remain in code.

## Provider capability matrix

See `public/package-06-evidence/provider-capability-matrix.json`.

The configured bundle.social client supports profile reads, service-list
updates, descriptions, categories, hours, attributes, media and place-action
links. It does not currently expose local-post publishing, offers, events,
post retrieval or performance metrics. External publishing is therefore kept
disabled and unverified in this package.

## Real evidence

- Fresh DeepSeek Flash post generation:
  `public/package-06-evidence/fresh-ai/abc-home-services-gbp-post.json`
- Fresh DeepSeek Flash website article generation:
  `public/package-06-evidence/fresh-ai/abc-home-services-website-article.json`
- Portable rendered content review artifact and screenshots:
  `public/package-06-evidence/browser/content-manager-demo.html`

## Validation

Full application test suite: 964 passed, 1 failed. The only failure is the
known unrelated `MetricServiceTest` ARPU baseline (expected 10.0 vs actual
0.51), documented separately in `AGENTS.md`.

External publication remains unverified because no authorized provider
capability exists for local-post publishing in DEV.
