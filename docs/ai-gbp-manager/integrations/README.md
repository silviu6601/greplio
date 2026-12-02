# Integration Documentation

Dedicated directory for verified integration notes. Endpoint, authentication,
permissions, limits and costs must be validated against official documentation
before reuse.

## Phase 4 verified usage

### bundle.social — Google identity

- Endpoint: `GET /api/v1/social-account/by-type`.
- Purpose: verify the isolated team/account and selected Google channel.
- Authentication: `x-api-key`; OAuth tokens remain provider-owned.
- Used fields: `type`, `teamId`, `id`, `externalId`, channel `id`, `name`,
  normalized `address` and optional `avatarUrl`.
- Identity rule: `socialAccount.externalId` must equal exactly one channel ID and
  the locally stored Google location ID.
- Timeout: 15 seconds. Phase 4 does not retry this read automatically.
- Limitation: this contract does not provide GBP categories, hours, services,
  website, description, rating/review totals or media inventory.
- Rate limits and invoice costs: not established by the verified contract; no
  paid bundle.social write is used.

### AI provider — Business Manager

- Provider/model: configured `deepseek` / `deepseek-flash`.
- API: OpenAI-compatible Responses API at `https://api.deepseek.com`.
- Purpose: structured assessment and prioritisation from verified facts.
- Authentication: bearer key from environment; never stored in evidence.
- Output: strict JSON validated deterministically before persistence.
- Pricing: published peak `$0.30` input / `$1.20` output per 1M tokens from
  `https://api-docs.deepseek.com/quick_start/pricing/`.
- Unknown model pricing fails closed before a request is sent.
- Timeout: 120 seconds; job retries: 2 with bounded backoff.

### DataForSEO

- Authentication: HTTP Basic credentials from environment.
- Location metadata: `GET /v3/serp/google/locations`; no profile charge observed.
- Current public business: `POST /v3/business_data/google/my_business_info/live`.
- Required search inputs: business name, resolved DataForSEO `location_code`,
  `language_code`.
- Observed live cost: `$0.0054` per business-profile request.
- Useful response fields include title, description, address, category,
  category IDs, phone, website, rating, review count, work hours, place ID, CID,
  feature ID and profile services.
- Location-name lookup is not accepted by the live business-info contract;
  the adapter resolves the authorized city/state/country to an exact
  DataForSEO location code first.
- Public results are attached only after strict place-ID equality or name plus
  address equality with a matching phone or website. Ambiguous or weakly
  corroborated results remain unresolved.
- No Maps local-rank tracking or competitor analysis is implemented in Phase 5.

### Google Business Profile

- bundle.social owns OAuth/token lifecycle and the selected Google publishing
  target. Direct Google OAuth is not implemented.
- Read endpoints used:
  - `GET /api/v1/misc/google-business/location`
  - `GET /api/v1/misc/google-business/location/categories/available`
  - `GET /api/v1/misc/google-business/location/attributes`
  - `GET /api/v1/misc/google-business/location/attributes/available`
  - `GET /api/v1/misc/google-business/location/service-list`
  - `GET /api/v1/misc/google-business/location/food-menus`
  - `GET /api/v1/misc/google-business/media`
  - `GET /api/v1/misc/google-business/location/search-keywords`
- Write contracts implemented behind deterministic execution:
  - `PATCH /api/v1/misc/google-business/location`
  - `PATCH /api/v1/misc/google-business/location/hours`
  - `PATCH /api/v1/misc/google-business/location/attributes`
  - `PATCH /api/v1/misc/google-business/location/service-list`
- No write endpoint was called during Phase 5 acceptance.
- API content retention: normalized provider content is limited to 30 calendar
  days; daily snapshots expire after 24 hours. Disconnect purges provider-owned
  context and unresolved profile proposals.

### SaaSykit and Filament

- SaaSykit owns tenancy, membership, permissions, billing and panel foundations.
- Filament v5/Livewire v4 provide customer and admin pages.
- No second RBAC, queue, billing or admin framework is introduced.

## Official references

- SaaSykit: https://saasykit.com/docs/
- DataForSEO: https://docs.dataforseo.com/v3/ and https://dataforseo.com/apis/serp-api
- bundle.social: https://info.bundle.social/api-reference/introduction and
  https://info.bundle.social/knowledge
- Google Business Profile: https://developers.google.com/my-business
- Business Profile API policies:
  https://developers.google.com/my-business/content/policies
- Google local ranking guidance: https://support.google.com/business/answer/7091
- Google representation guidelines:
  https://support.google.com/business/answer/3038177

## Current code locations

- bundle.social and Google connection:
  `app/Services/GoogleBusiness/BundleSocialClient.php`,
  `app/Services/GoogleBusiness/GoogleBusinessConnectionService.php`, and
  `app/Http/Controllers/GoogleBusinessCallbackController.php`.
- AI providers: `app/Services/AiBrain/AiProviderRouter.php`,
  `app/Services/AiBrain/AiPricing.php`, and `app/Services/AiBrain/BudgetGuard.php`.
- Business AI Manager:
  `app/Services/BusinessManager/`, `app/Jobs/RunBusinessAssessmentJob.php`, and
  `app/Console/Commands/DispatchBusinessAssessments.php`.
- Profile optimization:
  `app/Services/ProfileOptimization/`,
  `app/Jobs/RunProfileOptimizationAudit.php`, and
  `app/Filament/Dashboard/Pages/ProfileOptimization.php`.
- DataForSEO: `app/Services/DataForSeo/DataForSeoClient.php`.
- Payments: `app/Http/Controllers/PaymentProviders/` (Stripe, Paddle, Lemon Squeezy).
- Onboarding UI:
  `app/Filament/Dashboard/Pages/Onboarding/` and
  `app/Filament/Dashboard/Pages/Dashboard.php`.

## To record per retained operation

Endpoint, auth method, field constraints, limits, commercial costs, failure modes,
error handling, required permissions, and a verification procedure. No endpoint
claim is considered verified until tested.
