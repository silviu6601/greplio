# Integration Audit

Date: 2026-11-30. Endpoint/permission claims below are taken from code and
existing docs, not newly validated against provider APIs.

## Official documentation registry

- SaaSykit: https://saasykit.com/docs/
- DataForSEO: https://docs.dataforseo.com/v3/ and https://dataforseo.com/apis/serp-api
- bundle.social: https://info.bundle.social/api-reference/introduction and
  https://info.bundle.social/knowledge
- Google Business Profile: https://developers.google.com/my-business

These are maintained under docs/ai-gbp-manager/integrations/.

## bundle.social (Google Business Profile via managed partner)

Files under `app/Services/Greplio/BundleSocial/` and
`app/Http/Controllers/Greplio/BundleSocialWebhookController.php`.

- `HttpBundleSocialClient` + `BundleSocialClientInterface` + selector/array fake.
- Workspace/account/location mapping and reconciliation
  (`BundleSocialWorkspaceResolver`, `SocialConnectionService`,
  `BundleGoogleBusinessConnectionService`).
- Review import and reply publishing (`BundleGoogleReviewClient`,
  `BundleGoogleReviewImportService`, `BundleReviewReplyPublisher`).
- Google post publishing (`BundleSocialPostClient`, `BundleGooglePostPublisher`).
- Webhook signature handling and audit logging (`SocialWebhookService`,
  `SocialAuditLogger`).
- Destination resolution with strict production guard
  (`LocationSocialDestinationResolver`).

Verdict: REFACTOR / KEEP the adapter as a verified reusable foundation. Re-verify
every endpoint, auth, and permission against the official bundle.social docs.

## DataForSEO

Files under `app/Services/Greplio/DataForSeo*`,
`app/Services/Greplio/BusinessProfileProviders/`,
`app/Services/Greplio/ReviewProviders/`, and async pingback controllers.

- Async task posting, pingback handlers, sync state, normalized review/profile data.
- Reviews, business info, business updates, and organic SERP methods are present.
- Geo-grid and additional GBP operations still need official endpoint/permission
  validation.

Verdict: REFACTOR where necessary; keep the async client and normalization as
reusable pieces.

## Google Business Profile connection

- `Filament/Dashboard/Resources/Locations/Pages/AddLocationFromGoogle.php` and
  `ConnectGoogleForLocation.php`.
- OAuth via bundle.social with explicit provider reconciliation after OAuth and
  for state verification (matches the V1 rule).

Verdict: REFACTOR into the new onboarding/location-connection flow.

## Payments

- Stripe, Paddle, Lemon Squeezy controllers under
  `app/Http/Controllers/PaymentProviders/` plus SaaSykit billing services.
- SaaSykit upstream behavior must be inspected (https://saasykit.com/docs and
  https://github.com/saasykit) before changing auth/billing flows.

Verdict: KEEP the verified SaaSykit billing foundation; remove unused provider
surfaces after dependency/usage audit.

## Messaging / notifications

- Twilio (auth SMS + deferred review-request SMS), ntfy, Telegram, email.
- Deferred: customer review-request SMS/email campaigns, CRM, POS, booking.

Verdict: DEFER customer messaging campaigns; KEEP auth/operational email.

## Not yet validated

No new endpoint, permission, capability, or response-shape claim is treated as
verified until it is tested against official documentation and (for writes) a
sandbox business.
