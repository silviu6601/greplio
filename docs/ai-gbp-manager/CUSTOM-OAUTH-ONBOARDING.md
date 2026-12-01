# Direct Google onboarding

Date: 2026-12-01. Branch: `refactor/ai-gbp-manager`.

Status: accepted and frozen on 2026-12-01 after the successful manual direct
OAuth journey. Phase 3 has not started.

## Decision

Greplio uses bundle.social's Custom UI Flow for Google Business Profile.
Bundle.social still owns Google authorization and tokens. Greplio owns the
welcome, business selection, approval state and local location import.

The normal customer path is:

1. Welcome or Your locations.
2. Connect Google Business Profile.
3. Google sign-in and consent.
4. Greplio business selection when the authorized target is not already known.
5. Your locations.

The hosted bundle.social portal is not called in the normal path.

## Contract

Greplio calls:

```http
POST /api/v1/social-account/connect
```

with the isolated `teamId`, `type = GOOGLE_BUSINESS`, and the session-bound,
expiring Greplio callback URL. The returned Google URL is accepted only when it
is HTTPS on `accounts.google.com`.

The callback fetches the actual provider account and verifies team, account type,
channel authorization and exact `externalId` before completing. If no target was
already selected, Greplio shows its authorized-business list and calls
`POST /api/v1/social-account/set-channel` after explicit customer selection.

## Experience comparison

| Measure | Previous hosted path | Direct custom UI path |
| --- | ---: | ---: |
| Greplio screens before Google | 2 | 1 |
| Provider-owned selection screen | Hosted portal picker | None |
| Greplio screens after Google | 1 selection or automatic completion | 1 selection or automatic completion |
| Greplio-originated clicks for happy path | 3 | 2 |
| Repeated business decisions | Up to 2 | 1 |
| Manual return action | Portal button | None |
| Mandatory primary-action scrolling measured in Greplio | 0 | 0 |

End-to-end elapsed time is not reported because a fresh Google consent requiring
the account owner has not been completed. The direct API and browser redirect
were measured independently.

## Business selection

- Multiple eligible businesses use native vertical radio rows.
- The primary action remains in the shared fixed action bar.
- A single eligible business is displayed directly with one `Add location`
  action and no unnecessary radio.
- Already-connected businesses are disabled and labelled.
- Long lists use search plus the same radio rows rather than an overflowing
  modal.
- `Use a different Google account` restarts the direct authorization.

## Security and callbacks

- Callback attempts are random, one-time, expiring, and bound to the user and
  exact onboarding/location record.
- Missing, expired, replayed and cross-record attempts cannot reconcile provider
  state.
- Completed onboarding repeats are distinguished from nonexistent requests.
- Callback parameters never prove success.
- Concurrent completion is protected by provider-channel cache locks, database
  transactions and row locks.
- Reconnect must match the existing local Google identity.

## Authorization reuse

Bundle.social documents authorization copying, and the current OpenAPI includes
Google Business in its reset-channel description. Greplio has not enabled copy
reuse because there is not yet a disposable authorized Google account proving
channel independence, disconnection coupling, token refresh/revocation and
provider limits. Existing working connections were not used for experimentation.

## Verification

- Manual direct OAuth journey accepted on 2026-12-01. The callback persisted
  `Harbor & Bean Coffee Co.` at `123 W Lake St, Chicago IL 60601, US`, with the
  provider team, unique channel and local Google identity all matching.
- Final browser verification rendered the selected native radio as
  `rgb(0, 201, 181)` and confirmed row click plus keyboard selection at all four
  target widths.
- Full PHPUnit suite: 505 passed, 1,966 assertions, 58.72s.
- Direct live provider contract: returned
  `accounts.google.com/o/oauth2/v2/auth`; temporary team cleaned up.
- Browser direct authorization: four viewports redirected to
  `accounts.google.com` with no hosted portal.
- First-location QA audit: 8 views and 4 direct-OAuth interactions across
  320/390/768/1440, covering the merged welcome screen, provider transparency,
  recovery and welcome restoration.
- Preserved-account browser audit: 20 views, 8 interaction groups, four direct
  OAuth hosts, zero overflow, console errors, page errors or CSP violations.
- Screenshots cover 320/390/768/1440 locations, recovery, multiple-business
  selection and single-business selection.
- No public Google content was modified.

Evidence:

- `evidence/bundle-social-custom-ui-contract.md`
- `evidence/bundle-social-custom-ui-contract.json`
- `evidence/phase2-live-google-initiation.json`
- `evidence/custom-oauth-first-location-audit.json`
- `evidence/phase2-preserved-ux-audit.json`
- `screenshots/phase2-preserved-ux-*.png`

## Remaining limitation

The account owner still needs to complete one fresh Google consent and real
callback return for final live acceptance. Authorization-copy reuse remains
deferred until a disposable authorized test path is available.
