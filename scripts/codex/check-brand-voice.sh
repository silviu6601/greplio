#!/usr/bin/env bash
set -euo pipefail

cd "$(git rev-parse --show-toplevel)"

php artisan test --compact --filter=BrandVoice
php artisan test --compact --filter=AiReply
php artisan test --compact --filter=Navigation
php artisan test --compact tests/Feature/GreplioTenantOwnerDashboardAccessTest.php
vendor/bin/pint --dirty --format agent
git diff --check
