# Security Audit

Date: 2026-11-30. No credential values are reproduced anywhere in this document.

## Confirmed credential exposure in Git history

Tracked path: `docs/old greplio env/.env.save` (136 lines, 4,932 bytes). It
contains non-empty values for, among others: `APP_KEY`, `AI_OPENAI_API_KEY`,
`DATAFORSEO_USER/PASS/WEBHOOK_TOKEN`, `DB_USERNAME/DB_PASSWORD`,
`MAIL_USERNAME/MAIL_PASSWORD`, `STRIPE_*`, `PADDLE_*`, `TWILIO_*`,
`TELEGRAM_BOT_TOKEN`, and `GOOGLE_REPORT_CATEGORIES_JSON`.

- Introduced in commits `3ca6e30c` and `15f78cb2`; still present in HEAD.
- The snapshot is stale: its `APP_KEY` differs from the live `.env` `APP_KEY`.
- Two additional copies exist under
  `storage/app/private/greplio/review-bundles/*/files/docs/old greplio env/.env.save`
  (test bundle artifacts, private storage, not web-served).

## Live environment

- `.env` itself is not tracked by Git (verified via `git ls-files` and object scan).
- `.env.testing` is tracked but contains placeholders (`sk_test` Stripe key,
  empty AWS/Pusher values); its `APP_KEY` differs from live.
- `app/Support/Greplio/Forensics/SecretScanPatterns.php` exists and defines scan
  patterns for private-artifact scans.
- A prior `docs/credential-rotation-review.md` (commit `16439c69`, since removed
  from the tree) already flagged this exact exposure and required human rotation.

## Required remediation (do not execute without approval)

1. Rotate every non-empty credential in the exposed snapshot, out of band.
2. Treat the snapshot as compromised across all refs, clones, forks, and backups.
3. Plan Git-history remediation (filter-repo/BFG or full rewrite) only after an
   approved security task; do not rewrite casually and do not invalidate live
   production credentials without an approved plan.
4. Remove `docs/old greplio env/.env.save` from the tree and add `.env.save` and
   the `docs/old greplio env/` directory to `.gitignore` in the approved cleanup.

## Audit scope findings

- Environment: secrets held in `.env` only; not committed. See ENVIRONMENT-AUDIT.md.
- Tenant isolation: dedicated tenancy services and permissions exist
  (`LocationAccessService`, Spatie permission roles, `tenant_user`).
  Baseline tenancy tests exist but many currently fail (see BASELINE-TESTS.md).
- Webhooks: controllers exist for Stripe, Paddle, Lemon Squeezy, bundle.social,
  DataForSEO pingbacks, and Twilio stop. Signature/verification code is present;
  behavior must be re-verified in the clean restart.
- Google account access: scoped OAuth via bundle.social and Google login provider
  settings; per-location connection state stored in `social_connections`.
- Logs: application writes provider/debug payloads under `storage/logs`; these are
  not in Git but require retention/redaction controls.

## Outstanding risks

- Provider/debug wording (e.g., DataForSEO) must not appear in customer UI.
- Historical credentials remain in GitHub until history remediation is approved.
- No evidence that exposed keys were ever revoked.
