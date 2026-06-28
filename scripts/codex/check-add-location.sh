#!/usr/bin/env bash
set -euo pipefail

cd "$(git rev-parse --show-toplevel)"

php artisan test --compact --filter=AddLocation
php artisan test --compact --filter=LocationResource
php artisan test --compact --filter=Onboarding
php artisan test --compact tests/Feature/GreplioTenantOwnerDashboardAccessTest.php
vendor/bin/pint --dirty --format agent
git diff --check
