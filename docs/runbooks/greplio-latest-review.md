# Greplio Latest Review

After every Codex task, the final report is printed in terminal AND written to:

https://dev.greplio.com/review/latest.txt

The user sees the report in terminal. ChatGPT reads the same report from the URL. latest.txt is not a replacement for terminal output — it mirrors it for ChatGPT review.

## FINAL TERMINAL REPORT + latest.txt CONTRACT

Every custom Codex prompt should define the exact report fields needed in a "FINAL TERMINAL REPORT + latest.txt CONTRACT" section. Codex creates that exact report, prints it in terminal, and writes it to latest.txt.

## Unique Temp Directory

```bash
RUN_DIR="$(mktemp -d /tmp/greplio-codex-review-XXXXXX)"
REPORT_PATH="$RUN_DIR/final-report.md"
TESTS_PATH="$RUN_DIR/tests.txt"
PINT_PATH="$RUN_DIR/pint.txt"
BUILD_PATH="$RUN_DIR/build.txt"
```

Never use `/tmp/codex-final-report.md`.

## Run

```bash
scripts/greplio-codex-finish.sh \
  --label=<feature-label> \
  --report="$REPORT_PATH"
```

The script prints the full report in terminal and writes it to latest.txt.

Final terminal line must always be:

REVIEW_URL=https://dev.greplio.com/review/latest.txt

## Route

`GET /review/latest.txt` — `text/plain`, `Cache-Control: no-store, no-cache, must-revalidate, max-age=0`

## Visible Terminal Output Requirement

The latest.txt URL is for ChatGPT review, but the user must also see the full report directly in Codex terminal. Command output transcripts and "ctrl+t" views are not sufficient.

At the end of every task Codex must:
- write the report to latest.txt
- print it through scripts/greplio-codex-finish.sh
- paste the full same report body in the final visible Codex response
- end with REVIEW_URL=https://dev.greplio.com/review/latest.txt
