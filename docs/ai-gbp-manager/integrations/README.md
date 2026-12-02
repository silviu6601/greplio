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

- Credentials may exist, but no current clean-rebuild DataForSEO adapter is used.
- No SERP, competitor, profile or review endpoint is assumed.
- Public-observation intake remains deferred until a verified adapter is added.

### Google Business Profile

- Direct Google API writes are not used.
- bundle.social owns OAuth/token lifecycle and selected publishing target.
- Phase 4 does not publish, reply, upload media or mutate public profile data.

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
- DataForSEO: no clean-rebuild adapter is currently wired; retain credentials
  without treating them as operational capability.
- Payments: `app/Http/Controllers/PaymentProviders/` (Stripe, Paddle, Lemon Squeezy).
- Onboarding UI:
  `app/Filament/Dashboard/Pages/Onboarding/` and
  `app/Filament/Dashboard/Pages/Dashboard.php`.

## To record per retained operation

Endpoint, auth method, field constraints, limits, commercial costs, failure modes,
error handling, required permissions, and a verification procedure. No endpoint
claim is considered verified until tested.
