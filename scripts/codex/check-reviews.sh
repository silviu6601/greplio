#!/usr/bin/env bash
set -euo pipefail

cd "$(git rev-parse --show-toplevel)"

php artisan test --compact --filter=Review
php artisan test --compact --filter=Reportable
php artisan test --compact --filter=ReplyDraft
php artisan test --compact tests/Feature/GreplioTenantOwnerDashboardAccessTest.php
vendor/bin/pint --dirty --format agent
git diff --check
