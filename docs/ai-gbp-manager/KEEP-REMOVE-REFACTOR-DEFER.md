# KEEP / REMOVE / REFACTOR / DEFER

Date: 2026-11-30. Classification is dependency-based and does not delete anything
during Phase 0. "Verified" means confirmed by tests executed in this audit; most
items are re-verify candidates.

## KEEP

- SaaSykit foundation: auth, registration, password recovery, tenancy,
  invitations, teams, roles/permissions, billing/subscription/order/payment
  scaffolding, Filament admin and dashboard panels.
- Laravel infrastructure: queues, Horizon, scheduler, mail, cache, Sanctum,
  Socialite, Telescope/dev tooling, deploy tooling (`deploy.php`, `docker/`,
  `infrastructure/`, `compose.yml`).
- Existing tenant/location records and provider identities (data preserved,
  not code).
- Useful testing and deployment infrastructure: `phpunit.xml`, Playwright
  browser QA helper, Pint/PHPStan configs.

Source roots: `app/Http/Controllers/Auth`, `app/Filament/Admin/Resources/*`
(SaaSykit-owned), `app/Filament/Dashboard/Resources/*` (billing/team/account),
`app/Services/*` (SaaSykit-owned billing/metrics), `config/`, `routes/`, `deploy.php`.

## REMOVE (after dependency/usage audit; nothing removed in Phase 0)

- Legacy customer dashboard destinations and obsolete pages not part of the new
  shallow navigation.
- Unused payment provider surfaces and unrelated SaaSykit template features.
- Obsolete experiment/step commands (many `Step20*`, `Step31*/32*/33*` experiment
  artifacts) and obsolete experiment docs.
- Duplicate/overlapping services, jobs, and commands once superseded.

Examples: `app/Console/Commands/Greplio/Step20*`,
`app/Console/Commands/Greplio/LocalVisibilityStep31aCommand.php`,
`app/Services/Greplio/Forensics/*Step*Artifact.php`, legacy `docs/step20*.md`.

## REFACTOR

- DataForSEO integration: keep async clients, pingback handlers, normalization;
  rebuild around a single typed sync layer with validated endpoints.
- bundle.social integration: keep the HTTP adapter, workspace/location mapping,
  connection portal, webhook verification, review import/publisher, post client;
  re-verify against official docs.
- Google Business Profile connection: fold into the new onboarding flow.
- Notification infrastructure: unify alert/notification delivery into one
  canonical action/request system (see TENANCY-NOTIFICATIONS-MOBILE.md).
- Review/content/SEO functionality: consolidate overlapping generators behind the
  Business AI Manager + shared prompt registry.
- Reports: consolidate weekly/monthly/executive/HQ report artifacts.

Source roots: `app/Services/Greplio/DataForSeo*`,
`app/Services/Greplio/BundleSocial/*`, `app/Services/Greplio/ReviewProviders/`,
`app/Services/Greplio/BusinessProfileProviders/`,
`app/Services/Greplio/AlertNotification*`, `app/Services/Greplio/CustomerSuccess/*`.

## DEFER

- Customer review-request SMS/email campaigns and recipients/templates.
- Twilio review-request sender.
- CRM, POS, booking integrations.
- Deferred messaging/CRM intelligence modules remain registered but not built.

Source roots: `app/Console/Commands/GreplioSendScheduledReviewRequestCampaignsCommand.php`,
`app/Services/Greplio/ReviewRequests/*` (campaigns), Twilio review-request sender.
Existing `routes/console.php` schedules the campaign command every minute; this
must be disabled in the isolated new runtime.

## Risks

- Dependency graphs must be audited before removal to avoid breaking SaaSykit
  billing/auth or shared services.
- Historical migrations and live tables must not be dropped during Phase 0.
