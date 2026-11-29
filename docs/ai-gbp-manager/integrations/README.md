# Integration Documentation

Dedicated directory for verified integration notes. Phase 0 records the registry
and current code locations; endpoint/auth/permission/limits must be validated
against official documentation before reuse.

## Official references

- SaaSykit: https://saasykit.com/docs/
- DataForSEO: https://docs.dataforseo.com/v3/ and https://dataforseo.com/apis/serp-api
- bundle.social: https://info.bundle.social/api-reference/introduction and
  https://info.bundle.social/knowledge
- Google Business Profile: https://developers.google.com/my-business

## Current code locations

- bundle.social: `app/Services/Greplio/BundleSocial/`,
  `app/Http/Controllers/Greplio/BundleSocialWebhookController.php`.
- DataForSEO: `app/Services/Greplio/DataForSeo*`,
  `app/Services/Greplio/BusinessProfileProviders/`,
  `app/Services/Greplio/ReviewProviders/`.
- Payments: `app/Http/Controllers/PaymentProviders/` (Stripe, Paddle, Lemon Squeezy).
- Google connection: `app/Filament/Dashboard/Resources/Locations/Pages/`.

## To record per retained operation

Endpoint, auth method, field constraints, limits, commercial costs, failure modes,
error handling, required permissions, and a verification procedure. No endpoint
claim is considered verified until tested.
