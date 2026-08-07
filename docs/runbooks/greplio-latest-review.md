# Greplio Latest Review

The latest Codex review is written to `public/review/latest.txt` and served at:

https://dev.greplio.com/review/latest.txt

## FINAL TERMINAL REPORT + latest.txt CONTRACT

After every completed task, Codex must:

```bash
cat > /tmp/codex-final-report.md <<'EOF'
<task-specific final report here>
EOF

php artisan greplio:write-latest-review \\
  --print \\
  --report=/tmp/codex-final-report.md \
  --label=<feature-label>

cat /tmp/codex-final-report.md
echo "REVIEW_URL=https://dev.greplio.com/review/latest.txt"
```

The command adds a freshness header (REVIEW_ID, BRANCH, HEAD, COMMIT_MESSAGE, GENERATED_AT, LABEL) before the exact report body. The report body is never auto-expanded or modified.

## Route

`GET /review/latest.txt` returns `text/plain` with `Cache-Control: no-store, no-cache, must-revalidate, max-age=0
