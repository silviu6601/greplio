# Phase 0 — AI GBP Manager reset
Date: 2026-11-29. Status: initial remote audit completed; local/runtime verification pending. No production changes authorized by this document.

## Product
Greplio is a done-for-you Google Business Profile manager for local businesses. Two outcomes: improve local visibility and collect genuine reviews. Target $99/location/month, 1,000 paying locations in 90 days (stretch), 95%+ routine automation. No routine dashboard login. One AI planning loop; deterministic authorization, execution and verification. Customer SMS/email invitations and external CRM integrations are deferred.

## Recoverable source baselines
- Default: greplio/dataforseo-review-provider at 1c0579ea269fdd7d7dd39d2d93b8447af175c4b1; backup/pre-ai-manager-2026-11-29.
- main: 34e121799570763e8631f4bdf3bc0b803a29f0b2; backup/pre-ai-manager-main-2026-11-29.
- Newest identified active development branch: greplio/fix-review-request-non-livewire-csv-upload, 51135bfcbc08bee1217cbd8e4b2b9e5bee4480d9 (2026-08-19, Simplify Google Business connection UX); backup/pre-ai-manager-latest-2026-11-29. All three backup refs verified by read-back. The latter is 583 commits ahead of the default, 0 behind. New refactor branch fast-forwarded to the latter without force. Actual deployed/local baseline remains unverified.

## Remote inventory
Latest tree: 1618c7534951c01a8da733914ff79b54afe927c2. Git tree untruncated: 2,291 tracked blobs, 1,015 app files, 164 migrations, 288 *Test.php files, 164 Greplio service files, 75 Greplio command files, 41 docs files. Composer specifies PHP ^8.4, Laravel ^13, Filament ^5, Livewire ^4, Horizon ^5.21, PHPUnit ^11. No .github/workflows files in inspected tree; Actions runs listing empty. Test presence is not a pass result.
Evidence: composer.json, routes/api.php, routes/console.php, config/services.php (names only), app/Models/Location.php, app/Models/SocialConnection.php, app/Services/Greplio/BundleSocial/HttpBundleSocialClient.php, BundleGoogleBusinessConnectionService.php, app/Services/Greplio/ReviewProviders/DataForSeo/DataForSeoClient.php, docs/greplio-current-state.md and docs/greplio-technical-architecture.md. Historical docs may be stale.

## Security blocker
Tracked path docs/old greplio env/.env.save is potentially sensitive. Do not fetch, print, archive or share contents. Inspect privately; rotate any real exposed credentials and plan history remediation across all refs, clones and backups as needed. Do not rewrite history casually. Confirm actual .env and backup files are ignored, restrict backup access, and run a secret scan with redacted output. Other odd root filenames (Bullying, Discrimination, Harmful., Low, Needs, Personal, Profanity., insufficient, new, not, null.) require classification before removal.

## Keep / refactor / defer
- Keep candidates: SaaSykit auth, tenancy, permissions, Stripe subscription and entitlement, Laravel queues, Horizon, mail, deploy tooling; existing tenant/location records and provider IDs. Verify with tests before declaring reusable.
- Keep integration candidates: BundleSocial HTTP adapter, workspace/account/location mapping, connection portal, webhook signature checks, review import/publisher and post client; DataForSEO async clients, pingback handlers, sync state, normalized profile and review data. DataForSEO client implements reviews, business info, business updates and organic SERP methods; geo-grid and additional GBP operations still need official endpoint/permission validation.
- Refactor candidates: overlapping AI reply/SEO/event generators, profile and review monitoring, reports, onboarding, notifications, customer dashboard, redundant services/commands. One business snapshot, manager plan and typed action workflow; no blanket removal of dependency graph.
- Defer: review request campaigns, recipients, templates, scheduled customer messaging, Twilio review-request sender and integrations. Existing routes/console.php schedules the campaign command every minute; explicitly disable in isolated new runtime and ensure no pending jobs send. Preserve historical consent, suppression and audit data. Do not disable auth SMS or delete production data by accident.
- Remove candidates after dependency/usage audit: unused payment provider surfaces, legacy dashboard navigation, unrelated template features and obsolete experiment docs. Do not remove historical migrations or drop live tables during Phase 0.

## Official documentation registry
- https://saasykit.com/docs/
- https://docs.dataforseo.com/v3/
- https://dataforseo.com/apis/serp-api
- https://info.bundle.social/api-reference/introduction
- https://info.bundle.social/knowledge
- https://developers.google.com/my-business
Keep these sources in docs/integrations and record exact endpoint, auth, field constraints, limits, commercial costs, failures, permissions and verification for each retained operation. No new endpoint claims validated in this initial remote audit.

## Required local/server gate before deletion
1. Record deployed/local branch, commit and dirty status without exposing secrets. Confirm baseline or preserve additional changes.
2. On trusted host, create private encrypted/off-host backup of full Git refs (mirror or bundle), uncommitted changes, .env, APP_KEY, auth config, database consistent dump, storage/uploads, deployment config and any durable pending work. Preserve secrets outside Git; test restore to isolated environment. Report only checksums, timestamps, restore result, schema counts and sanitized paths, never raw backup contents.
3. Isolated sandbox only: disable outbound mail/SMS, provider mutations, real billing, scheduler and workers before testing. Use test database and fake integrations; validate no production host/credentials. Inspect existing pending jobs before any deployment or queue changes.
4. Capture composer validate, dependency versions, route and schedule lists, migration status, php artisan test, Pint and PHPStan results. Record exit codes, failures, test counts; run targeted tenancy/billing/integration tests. Do not claim tests passed without execution.
5. Produce dependency-based keep/remove/refactor matrix with source references, migration compatibility and proposed files to change; approve reset scope before deleting. Never use migrate:fresh on real data.
6. Plan credential remediation and obtain authorized connection checks on sandbox business only. Prove read-back and idempotency before enabling authorized writes.
7. Commit audit evidence on refactor branch; provide sanitized verification ZIP and commit links. No environment secrets, customer data or raw provider payloads in archive.

## Phase 1 target
Minimal onboarding and billing, location connection, business facts with provenance, manager plan, action lifecycle (proposed/awaiting approval/authorized/executing/verified/failed), simple scheduler and audit log. Later SEO/Profile Guard, content, review kit/replies, secure customer action links and reports; finally customer SMS/email and CRM. Do not build until Phase 0 gates pass.

## Acceptance
Initial remote audit and three Git snapshots are complete. Full local backup/restore, live deployment identification, secret remediation, executed baseline tests, full dependency audit and approved cleanup plan are OPEN. No existing product source deleted, no production data touched, no live provider calls made.
