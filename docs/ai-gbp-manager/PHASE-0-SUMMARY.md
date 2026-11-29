# Phase 0 — Summary

Date: 2026-11-30. Status: complete pending independent review. No product source
was deleted, no production data was touched, and no live provider calls were made.

## What Phase 0 established

1. Verified the three GitHub backup branches exist and were read back.
2. Identified the actual latest implementation: the local, unpushed branch
   `greplio/original-product-evolution` at `e4e1985d` (556 commits ahead of the
   GitHub `refactor/ai-gbp-manager` base `51135bfc`).
3. Created and verified a complete backup: git bundle (all 311 refs), consistent
   MySQL dump, live `.env`, QA auth state, uploads, and deployment config, all in
   an AES-256 encrypted archive outside Git.
4. Confirmed credential exposure in Git history via `docs/old greplio env/.env.save`
   and two copies under `storage/app/private/greplio/review-bundles/`.
5. Executed the baseline: composer validate, route/schedule/migration inspection,
   full PHPUnit suite, PHPStan, and Pint dry-run.
6. Inventoried models, services, commands, jobs, routes, schedules, migrations,
   integrations, AI prompts/generators, and UI components.
7. Classified functionality into KEEP / REMOVE / REFACTOR / DEFER.
8. Preserved the test account and documented a clean-onboarding plan.
9. Produced the clean-restart plan, target architecture, roadmap, decisions, and
   risks/blockers.

## Key numbers (local HEAD `e4e1985d`)

- PHP 8.5.4, Laravel 13.12.0, Filament 5, Livewire 4, Horizon 5.
- 173 models, 562 services (511 under `app/Services/Greplio`), 175 console
  commands (121 Greplio), 66 controllers, 50 Livewire classes, 411 Filament
  files, 35 jobs, 29 policies, 236 migrations, 471 test files.
- 489 routes (451 GET), 37 scheduled commands, 236 migrations applied / 0 pending.
- Database: `greplio` 194 tables; `greplio_testing_lv` 130 tables.
  Row counts: tenants 58, users 21, locations 64, reviews 442, social connections 14.
- Tests: 160 failed, 2 skipped, 4681 passed (21913 assertions), 1576.89s.
- PHPStan level 3: 1000+ errors (truncated; requires >=2G single worker on this box).
- Pint: 9 files require formatting.

## Test account

The preserved test account is `tomtoe6600@gmail.com` (has a password hash,
4 tenants, primary "Tom Toe workspace #1" with 5 locations). The address
`tomtoe6600@yahoo.com` named in the request does not exist in the database; this
discrepancy is recorded in RISKS-AND-BLOCKERS.md.

## Most important blockers

- Credential rotation and Git-history remediation require explicit human approval.
- Off-host backup copy is a manual step not yet performed in this environment.
- `tomtoe6600@yahoo.com` vs `tomtoe6600@gmail.com` discrepancy.
- 160 failing baseline tests must be triaged before a clean restart is green.

See REVIEW-INDEX.md for paths to every artifact.
