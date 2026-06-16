# Greplio Restore Point 20260616-201124

## Snapshot

- Timestamp: `20260616-201124`
- Branch: `greplio/fix-review-request-non-livewire-csv-upload`
- Commit: `b2e7583acdc5ccf605bd87c023987ae97ac89a80`
- Tag: `restore-point-greplio-20260616-201124`
- Backup branch: `backup/restore-point-20260616-201124`
- App URL: `https://dev.greplio.com/`
- App env: `local`
- Laravel: `13.12.0`
- PHP: `8.5.4`
- Database: `greplio`
- Dump: `storage/app/backups/manual/greplio-db-20260616-201124.sql.gz`
- Dump size: `7.6M`

## Health Counts

- Users: `3`
- Tenants: `2`
- Products: `3`
- Plans: `3`
- Plan prices: `3`
- Currencies: `104`
- USD exists: `true`

## Verification

- `composer install --no-interaction --prefer-dist`: passed after approved local filesystem access.
- `npm install`: passed.
- `npm run build`: passed with existing Vite chunk-size warning.
- `php artisan app:export-configs`: passed.
- `php artisan optimize:clear`: passed.
- `gzip -t storage/app/backups/manual/greplio-db-20260616-201124.sql.gz`: passed.
- Dump inspection found `users`, `tenants`, `plans`, and `currencies` table definitions.
- Temporary restore verification: not performed; the app database user does not have permission to create the temporary verification database.
- Horizon: running.

## Readiness Summary

- Billing readiness: `warning`.
- Billing failures: `0`.
- Billing warnings: enterprise product missing; plan-level Lemon Squeezy provider data still present for Starter, Growth, and Scale; Scale has missing or invalid `max_locations` metadata.
- Staging smoke test: `warn`.
- Smoke summary: `19` pass, `6` warn, `0` fail.

## Restore Commands

```bash
php artisan down --secret="restore-access-token"
git fetch --all --tags
git checkout restore-point-greplio-20260616-201124
composer install --no-interaction --prefer-dist
npm install
npm run build
```

Before restoring this dump, create a fresh backup of the current database.

```bash
BACKUP_PATH="storage/app/backups/manual/greplio-db-20260616-201124.sql.gz"
# Restore the selected dump into the target database using approved local credentials.
zcat "$BACKUP_PATH" | mysql <database-name>

php artisan migrate --force
php artisan app:export-configs
php artisan optimize:clear
php artisan horizon:terminate
sudo systemctl restart greplio-horizon || true
php artisan horizon:status || true

php artisan greplio:billing-readiness --json
php artisan greplio:staging-smoke-test --json
curl -I https://dev.greplio.com/
curl -I https://dev.greplio.com/login

php artisan up
```
