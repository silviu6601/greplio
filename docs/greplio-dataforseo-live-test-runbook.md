# Greplio DataForSEO Live Test Runbook

## Prerequisites

- Run only in staging or another explicitly approved non-production environment.
- DataForSEO credentials are configured in the environment.
- Horizon is running: `php artisan horizon:status`.
- Scheduler is running through cron/systemd `php artisan schedule:run`, or commands are run manually.
- Tenant and location exist.
- Review/profile checks need an `external_location_identities` row with CID or place id.
- Do not commit credentials or paste provider secrets into diagnostics.

## Dry Run

```bash
php artisan greplio:dataforseo-live-check --tenant=TENANT --operation=all --dry-run
```

Dry-run mode makes no DataForSEO HTTP calls. It reports credential presence, selected tenant/location, configured identities, and current stored counts.

## Real Provider Call

```bash
php artisan greplio:dataforseo-live-check --tenant=TENANT --location=LOCATION --operation=business_profile --execute --confirm-live-provider
```

Use repeated or comma-separated `--operation` values: `review_sync`, `business_profile`, `seo_snapshot`, `seo_events`, `seo_suggestions`, or `all`. Default `--limit=1` keeps live checks small.

## Queue Processing

```bash
php artisan horizon:status
php artisan greplio:failed-jobs-audit --include-seo-data
```

If a DataForSEO task remains pending, let Horizon process follow-up jobs and run the scheduled task checkers:

```bash
php artisan greplio:check-dataforseo-review-tasks
php artisan greplio:check-dataforseo-business-profile-tasks
```

## Database Verification

Expected tables by operation:

- `review_sync`: `review_sync_runs`, `reviews`, `provider_raw_payloads`.
- `business_profile`: `business_profile_sync_runs`, `business_profile_snapshots`, `provider_raw_payloads`.
- `seo_snapshot`: `location_seo_provider_tasks`, `location_business_posts`, `location_seo_snapshots`.
- `seo_events`: `location_seo_provider_tasks`, `location_seo_event_opportunities`.
- `seo_suggestions`: `location_seo_suggestions`, `location_seo_suggestion_events`.

Every stored row must keep the selected `tenant_id` and `location_id`.

## Rollback And Safety

- Do not delete real provider data as part of a live check.
- Do not commit credentials or provider payloads.
- Demo resets should only affect demo-marked data.
- Use `--json` if the output will be archived; it is sanitized and excludes secrets.

## Troubleshooting

- Credentials missing: configure staging secrets outside git, then rerun dry-run.
- Provider task pending: wait, then run the relevant `greplio:check-dataforseo-*` command.
- Provider error: check sanitized `error_message` and DataForSEO account logs.
- Stale task: run `php artisan greplio:failed-jobs-audit --include-seo-data`.
- Queue job failed: inspect Horizon failed jobs and retry after fixing the provider or data issue.
- Rate limit or insufficient credits: confirm DataForSEO account limits/credits and retry later.
