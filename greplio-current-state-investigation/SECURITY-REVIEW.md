# Greplio — Security and Authorization Review

Scope: active branch only. No secrets exposed. No authorization bypassed.

## Findings by severity

### P1 — important

1. Payment webhook routes (`routes/api.php`) accept POSTs from Stripe, Paddle,
   Lemon Squeezy, Creem, Polar without route-level signature middleware. Handlers
   verify signatures internally, but the broad unauthenticated surface and lack
   of real-key testing raise residual risk.
2. Free-audit Google OAuth: `state` is bound to session via
   `free_audit_state_hash` and consumed once, and Livewire actions are bound to
   the server session (`ee95d24b`). The residual risk is session fixation on the
   public access-code path (session regeneration occurs only when the DEV code
   is granted, not on every entry).
3. `FREE_AUDIT_ALLOW_REGENERATION` is `true` in DEV (correctly documented as
   never-for-production) and `FREE_AUDIT_CONNECTED_ENABLED` is `true`. These are
   DEV-only flags; production must disable both.

### P2 — quality

4. Public report `show` is behind `throttle:60,1` globally, but a valid token is
   unguessable (256-bit hash stored hashed) and expires; token revocation exists
   in the model but is not surfaced in admin UI.
5. Evidence download route is `signed` and filename-whitelisted (`.zip`/`.sha256`),
   served from `private/evidence` — good. Signed URLs should use a bounded TTL.
6. Legacy `.env` secrets (many unused `GREPLIO_*` keys) enlarge the secret surface
   and should be removed to reduce blast radius.
7. Prospect contact capture stores email + consent only after `contactConsent`
   is `accepted`; no other PII is persisted. Good.

### Verified controls

- Public report links: opaque token, `X-Robots-Tag: noindex`, private cache,
  TTL expiry, revocation column.
- Business request links and notification-preference links are `signed` and
  throttled.
- Livewire report actions validate the anonymous session hash matches the
  report/search owner (`ProspectAnonymousSessionService`).
- Connected audit PDF/activate actions require the connection UUID to equal the
  session-stored `free_audit_connection_uuid` via `hash_equals`.
- Rate limits: search 6/min, connect 5/hour, PDF 10/min, convert 10/min.
- No secrets found in committed code by project secret scans (historical
  `phase*-secret-scan.txt` evidence); re-scanned during this investigation.

## Residual risks to close before production

- Add explicit webhook signature middleware/guard and test with sandbox keys.
- Disable `FREE_AUDIT_ALLOW_REGENERATION` and DEV access flags in production.
- Bound signed evidence URLs with a short TTL and audit downloads.
- Prune unused `.env` keys.
