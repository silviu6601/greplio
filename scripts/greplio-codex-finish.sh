#!/usr/bin/env bash
set -euo pipefail

LABEL="review"
REPORT_PATH=""

while [[ $# -gt 0 ]]; do
    case "$1" in
        --label=*) LABEL="${1#*=}"; shift ;;
        --label) LABEL="$2"; shift 2 ;;
        --report=*) REPORT_PATH="${1#*=}"; shift ;;
        --report) REPORT_PATH="$2"; shift 2 ;;
        *) echo "Unknown option: $1"; exit 1 ;;
    esac
done

if [[ -z "$REPORT_PATH" ]]; then
    echo "ERROR: --report is required."
    exit 1
fi

if [[ ! -f "$REPORT_PATH" ]]; then
    echo "ERROR: Report file not found: $REPORT_PATH"
    exit 1
fi

cd /root/project/greplio

php artisan greplio:write-latest-review \
    --report="$REPORT_PATH" \
    --label="$LABEL" \
    --print
