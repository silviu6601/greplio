#!/usr/bin/env bash
set -euo pipefail

cd "$(git rev-parse --show-toplevel)"

php artisan test --compact --filter=AdvancedMonitoring
php artisan test --compact --filter=ReviewSync
php artisan test --compact --filter=ProfileSync
php artisan test --compact --filter=BusinessProfile
php artisan test --compact tests/Feature/GreplioTenantOwnerDashboardAccessTest.php
vendor/bin/pint --dirty --format agent
git diff --check
