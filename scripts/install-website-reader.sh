#!/bin/sh
# Copies the website reader where the unprivileged browser user can read it. Rerun after the reader,
# Playwright or the browser changes. Usage: CHROMIUM=/path/to/chrome-headless-shell scripts/install-website-reader.sh [/opt/greplio-browser]
set -eu
root=$(cd "$(dirname "$0")/.." && pwd)
target=${1:-/opt/greplio-browser}
install -d -m 0755 "$target" "$target/scripts" "$target/node_modules" "$target/chromium"
install -m 0644 "$root/scripts/collect-website-observations.mjs" "$target/scripts/"
cp -a "$root/node_modules/playwright" "$root/node_modules/playwright-core" "$target/node_modules/"
cp -a "$(dirname "$CHROMIUM")/." "$target/chromium/"
chmod -R a+rX,go-w "$target"
