#!/usr/bin/env bash
set -euo pipefail

cd "$(git rev-parse --show-toplevel)"

echo "== Latest logs =="
ls -lah storage/logs 2>/dev/null | tail -20 || true

echo
echo "== High-signal recent errors =="
grep -RInE "CRITICAL|ERROR|Exception|TimeoutExceededException|SQLSTATE|insufficient_quota|cURL error|failed|Failed" storage/logs/*.log 2>/dev/null \
  | tail -120 || true

echo
echo "== Failed jobs =="
php artisan queue:failed || true

echo
echo "== Horizon =="
php artisan horizon:status || true
