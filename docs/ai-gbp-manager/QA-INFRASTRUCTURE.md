# Greplio QA infrastructure

Date: 20 December 2026 · Scope: development productivity and QA infrastructure only.
This package does not start R3, redesign Greplio, or add customer-facing functionality.

## Purpose

Codex can now operate the actual Greplio application in a browser, inspect visual
results, identify known implementation defects, distinguish successful from failed
workflows, and produce reproducible evidence before requesting independent review.

## Machine inventory

| Item | Value |
| --- | --- |
| Operating system | Ubuntu 26.04 LTS, x86_64 |
| CPU / RAM | 4 vCPU (AMD EPYC-Genoa) / 7.6 GB RAM |
| Disk | 150 GB root, about 21 GB free at start |
| Node.js / npm | v24.15.0 / 11.12.1 |
| PHP / Composer | 8.5.4 / 2.10.0 |
| Laravel | 13.44.1 |
| Codex CLI | 0.179.0 |
| Playwright Test | 1.62.1 (project-local) |
| Playwright CLI | 0.1.27 (global, user scope) |
| @axe-core/playwright | 4.14.1 (project-local) |
| Chromium | installed (project Playwright cache + Chrome for Testing) |
| Firefox / WebKit | installed with system dependencies for optional compat checks |
| FFmpeg / ImageMagick / Poppler / jq / gh / Tesseract | already present |
| Mailpit | 1.35.1 (installed to /usr/local/bin) |
| Pillow / scikit-image | 12.1.1 / 0.26.0 (apt) |

## What was already present

Node, npm, PHP, Composer, Codex CLI, FFmpeg, ImageMagick, Poppler, jq, GitHub CLI,
Tesseract, an existing `@playwright/test` setup and an existing local Playwright browser
cache were already installed. The existing `.browser-qa/` scripts and `tests/browser-qa/`
audits are preserved and are not replaced by this package.

## What was installed

- `@playwright/cli` globally and its official Codex skill via
  `playwright-cli install --skills=agents` (skill: `.agents/skills/playwright-cli`).
- `@axe-core/playwright` and `dotenv` as project dev dependencies.
- Mailpit binary (user/system scope, no production mail changes).
- `python3-pil` and `python3-skimage` via apt for image analysis.
- Firefox and WebKit Playwright browsers with their system dependencies for
  optional cross-browser compatibility checks.

## Application runtime

The QA app runs on a dedicated local port with HTTP-safe overrides so Filament redirects
and session cookies work over plain HTTP:

```bash
APP_URL=http://127.0.0.1:8010 SESSION_SECURE_COOKIE=false php artisan serve --host=127.0.0.1 --port=8010
```

The dedicated QA account is user 88 (tenant 44, location 75) in the local `greplio_clean`
database. Credentials live only in the gitignored `.env.playwright`.

Database and mail are isolated from production:

- Database: local MySQL `greplio_clean`.
- Queue: Redis (existing local configuration; no production worker changes).
- Mail: Mailpit can capture local SMTP delivery on its own port without sending real mail.

## Optional tooling decision

PHPStan/Larastan, Lighthouse, Chrome DevTools MCP and Telescope were investigated but are
not installed by default. PHPStan on this large legacy codebase would require a broad
baseline before it adds value, and Lighthouse/DevTools MCP overlap with the existing
Playwright flow. They remain optional and can be added later without changing this design.

## Evidence and verification

- `npm run qa:verify` runs deterministic evidence validation.
- `npm run qa:doctor` reports installed tools, versions and readiness.
- `npm run qa:full` runs the fast targeted pipeline.

See `QA-COMMANDS.md`, `CODEX-SKILLS.md` and `VISUAL-ACCEPTANCE.md`.
