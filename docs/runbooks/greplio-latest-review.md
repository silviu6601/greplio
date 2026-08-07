# Greplio Latest Review

After every Codex task, the latest review is automatically written and served at:

https://dev.greplio.com/review/latest.txt

The user does not need to copy/paste full Codex results to ChatGPT. They can simply say "inspect latest review and continue" and ChatGPT will read the review URL.

## Unique Temp Directory

All Codex prompts use a unique Greplio-specific temp directory:

```bash
RUN_DIR="$(mktemp -d /tmp/greplio-codex-review-XXXXXX)"
REPORT_PATH="$RUN_DIR/final-report.md"
```

Never use `/tmp/codex-final-report.md`.

## Helper Script

```bash
scripts/greplio-codex-finish.sh \
  --label=<feature-label> \
  --report="$REPORT_PATH"
```

## Route

`GET /review/latest.txt` — `text/plain`, `Cache-Control: no-store, no-cache, must-revalidate, max-age=0`
