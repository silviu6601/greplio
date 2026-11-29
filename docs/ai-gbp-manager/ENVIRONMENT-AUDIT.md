# Environment Audit

Date: 2026-11-30. Values are intentionally omitted; only key names and shapes are
recorded.

## Tracked env-like files

- `.env.example` — standard example file (non-secret).
- `.env.testing` — placeholders only (`sk_test` Stripe key, empty AWS/Pusher,
  non-live APP_KEY). Safe.
- `.env.playwright.example` — example template.
- `docs/old greplio env/.env.save` — EXPOSED; see SECURITY-AUDIT.md.

The live `.env` is untracked.

## Live `.env` key groups (names only)

- Framework: APP_ENV, APP_KEY, APP_URL, APP_DEBUG, LOG_*, SESSION_*, CACHE_DRIVER,
  QUEUE_CONNECTION, REDIS_*, FILESYSTEM_DISK.
- Database: DB_CONNECTION/HOST/PORT/DATABASE/USERNAME/PASSWORD.
- Mail: MAIL_MAILER/HOST/PORT/USERNAME/PASSWORD/FROM_*.
- Payments: STRIPE_*, PADDLE_*, LEMON_SQUEEZY_*, PAYMENT_PRORATION_ENABLED.
- Providers: DATAFORSEO_*, BUNDLE_SOCIAL_*, GOOGLE_MAPS_BROWSER_KEY,
  GOOGLE_PLACES_API_KEY, GOOGLE_CLIENT_ID/SECRET.
- AI: GREPLIO_OPENAI_API_KEY, DEEPSEEK_*, and many `GREPLIO_*_MODEL`,
  `GREPLIO_*_REASONING_EFFORT`, `GREPLIO_*_MAX_OUTPUT_TOKENS`, `GREPLIO_*_ENABLED`
  feature flags.
- Messaging: TWILIO_*, GREPLIO_NTFY_*, TELEGRAM_BOT_TOKEN.
- QA/browser: PLAYWRIGHT_BASE_URL/EMAIL/PASSWORD/TENANT_UUID.
- Admin/audit: ADMIN_PASS, GREPLIO_AUDIT_*.

## Observations

- A large number of Greplio-specific feature flags and AI model knobs are stored
  in `.env`; the clean restart should consolidate these into versioned config and
  the Admin AI Brain rather than unbounded env surface.
- Multiple AI providers are configured (OpenAI and DeepSeek) behind a router.
- DataForSEO and bundle.social both have active credentials in the live env.
- Provider/debug wording must not leak into customer UI (existing rule).

## Preservation

The live `.env` is included only in the encrypted backup (mode 600). It is never
printed, committed, or included in any verification archive.
