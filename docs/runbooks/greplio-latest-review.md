# Greplio Latest Review

The latest Codex review is written to `storage/app/greplio/review/latest.txt` and served at:

https://dev.greplio.com/review/latest.txt

## Unique Temp Directory

All Greplio Codex prompts must use a unique Greplio-specific temp directory per run to avoid collisions with other projects like DentalPostify:

```bash
RUN_DIR="$(mktemp -d /tmp/greplio-codex-review-XXXXXX)"
REPORT_PATH="$RUN_DIR/final-report.md"
TESTS_PATH="$RUN_DIR/tests.txt"
PINT_PATH="$RUN_DIR/pint.txt"
BUILD_PATH="$RUN_DIR/build.txt"
```

Do not use generic `/tmp/codex-final-report.md` or `/tmp/tests.txt`.

## FINAL TERMINAL REPORT + latest.txt CONTRACT

After every completed task:

```bash
cat > "$REPORT_PATH" <<'EOF'
<task-specific final report here>
EOF

php artisan greplio:write-latest-review \
  --report="$REPORT_PATH" \
  --label=<feature-label> \
  --print

echo "REVIEW_URL=https://dev.greplio.com/review/latest.txt"
```

The command adds a freshness header (REVIEW_ID, BRANCH, HEAD, COMMIT_MESSAGE, GENERATED_AT, LABEL) before the exact report body.

## Route

`GET /review/latest.txt` returns `text/plain` with `Cache-Control: no-store, no-cache, must-revalidate, max-age=0`.
