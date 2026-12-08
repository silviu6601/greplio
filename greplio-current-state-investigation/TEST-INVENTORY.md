# Greplio — Test Inventory and Verification

Run performed 2026-12-08 on branch `refactor/ai-gbp-manager` (HEAD `d8c4ec82`).

## Suite results

| Check | Command | Result |
| --- | --- | --- |
| Full PHPUnit suite | `php artisan test --compact` | 685 passed, 2796 assertions, 123.43s |
| Pint | `vendor/bin/pint --dirty --format agent` | passed |
| Composer validation | `composer validate --no-check-publish` | valid |
| Vite build | `npm run build` | built (one chunk-size warning, not an error) |

Test bootstrap uses `phpunit.xml` with `DB_DATABASE=greplio_testing`,
`DB_USERNAME=root`, `DB_PASSWORD=`, `QUEUE_CONNECTION=sync`. This is a shared
seeded testing database; no production/development data is modified.

## Test distribution

- `tests/Feature/` — 20+ Greplio feature tests including
  `AiBrainResearchLifecycleTest`, `AiBrainHardeningTest`, `AiBrainTest`,
  `BusinessAiManagerFoundationTest`, `ComprehensiveProfileAuditTest`,
  `ConnectedFreeAuditTest`, `ProspectIntelligenceTest`,
  `ScoringIntelligenceLifecycleTest`, `ProfileOptimizationFoundationTest`,
  `ProfileGuardTest`, `GoogleLocationLifecycleTest`, `GoogleBusinessOnboardingTest`,
  `LocationAccessTest`, `MultiLocationIsolationTest`, `DesignSystemTest`,
  `EvidenceDownloadTest`, `TypedAdaptiveReviewTest`.
- `tests/Unit/` — `PreparedWorkServiceTest`, `ProfileReadinessScoreTest`,
  `SearchIntelligenceServiceTest`, `GeographicRankingScanServiceTest`,
  `ManagementPlanServiceTest`, `ConnectedIdentityMatcherTest`,
  `ProspectEvidenceValidatorTest`, `ProspectOpportunityNormalizationTest`.
- `tests/browser-qa/*.mjs` — Playwright journeys (public audit, connected audit,
  design consistency, AI Brain, profile optimization, prospect intelligence).
- `tests/e2e/*.spec.ts` — Playwright specs (location SEO legacy, visual screenshots).

## Mocked vs actual

- Provider clients (bundle.social, DataForSEO) are mocked in feature tests with
  `Http::fake()` or fakes; no external provider calls occur in tests.
- Actual provider calls happened only through manual DEV journeys and the
  benchmark scripts, recorded in `prospect_provider_calls` (1014) and
  `provider_cost_events` (994).
- No real Google OAuth, profile modification, publishing, or customer messaging
  occurred during this investigation.

## Known gaps / untested journeys

- Live connected Google-consent journey (human OAuth gate).
- Stripe checkout (keys and plan absent).
- Actual profile write execution (intentionally read-only).
- Visual acceptance (pending independent ChatGPT review).

## Shared database testing safeguards

- Tests use a dedicated `greplio_testing` database.
- Historical note: `ScoringIntelligenceLifecycleTest` previously used
  `RefreshDatabase` and wiped the shared testing DB mid-suite; this was fixed and
  the suite is green (see `BIG-CHUNK-1-CHECKLIST.md`).
