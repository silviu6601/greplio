# bundle.social contract — Phase 2 Google connection

Verified 2026-11-30 against the current official documentation at
https://info.bundle.social (API reference + hosted connect flow + platform
parameters). These are the only endpoints used by Phase 2 onboarding.

## Create isolated team per customer location
POST /api/v1/team/
Body: { "name": "Greplio - <location name>" }
Auth: x-api-key
Response: { "id": "team_...", "name": "...", ... }

## Hosted Google Business Profile connection
POST /api/v1/social-account/create-portal-link/
Body:
{
  "teamId": "team_...",
  "socialAccountTypes": ["GOOGLE_BUSINESS"],
  "redirectUrl": "https://<host>/dashboard/<tenant>/google-callback?location=<id>",
  "expiresIn": 30,
  "hidePoweredBy": true
}
Response: { "url": "https://bundle.social/connect?token=..." }

## Explicit reconciliation / location discovery
GET /api/v1/social-account/by-type?teamId=<team>&type=GOOGLE_BUSINESS
Auth: x-api-key
Response includes the connected account and `channels[]`, where each channel has
`id`, `name`, `address` and optional `avatarUrl`. The customer selects one
channel, which Greplio stores as the remote Google location id/name/address.

## Ownership and safety
- bundle.social owns OAuth and provider tokens.
- Greplio stores only team/account/channel ids and display metadata.
- No webhook is required for this phase; the callback performs explicit
  reconciliation.
- No publishing, review reply, email or SMS action is performed by onboarding.
- Provider calls occur only on explicit customer actions/callback.
