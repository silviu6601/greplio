# bundle.social contract — Phase 2 Google connection

> Historical. Normal onboarding now uses `POST /api/v1/social-account/connect`
> directly. See `bundle-social-custom-ui-contract.md`.

Verified 2026-11-30 from the current official OpenAPI document:
`https://api.bundle.social/swagger-json`, linked from
`https://info.bundle.social/api-reference/openapi`.

Base URL: `https://api.bundle.social`
Authentication: `x-api-key`

## API health

`GET /api/v1`

Used for a non-destructive configuration/connectivity check.

## Create isolated team per location setup

`POST /api/v1/team/`

```json
{
  "name": "Greplio - <location name>"
}
```

The provider requires a team name between 3 and 80 characters. The response
provides the remote `id`, which Greplio stores as `bundle_team_id`.

## Hosted Google Business Profile connection

`POST /api/v1/social-account/create-portal-link`

```json
{
  "teamId": "team_...",
  "socialAccountTypes": ["GOOGLE_BUSINESS"],
  "redirectUrl": "https://<host>/dashboard/<tenant>/google-callback?onboarding=<id>",
  "expiresIn": 30,
  "hidePoweredBy": true
}
```

The provider owns the Google OAuth UI, consent and tokens. `expiresIn` is in
minutes and must be between 5 and 2880. The callback may return
`google-business-callback` or `google-business-not-enough-permissions`.

## Explicit account reconciliation and location discovery

`GET /api/v1/social-account/by-type?teamId=<team>&type=GOOGLE_BUSINESS`

The response is the connected account object. `channels[]` contains the Google
Business locations available to that account. Each channel includes `id`,
optional `name`, `address` and `avatarUrl`.

Greplio uses the selected channel as the source of the location name and
address. The user is not asked to type those Google-owned fields manually.

## Disconnect Google Business Profile

`DELETE /api/v1/social-account/disconnect`

```json
{
  "teamId": "team_...",
  "type": "GOOGLE_BUSINESS"
}
```

The provider documentation states that this removes the social account from
scheduled posts. Greplio clears its local Google ids and keeps the location and
team available for reconnect.

## Delete an incomplete isolated team

`DELETE /api/v1/team/{id}`

This permanently deletes the team, connected accounts, posts and uploads.
Greplio calls it only when cancelling a pending onboarding or deliberately
removing a location, after the relevant confirmation.

## Tested failure behavior

- `404` while reading an account or deleting a missing team is treated as
  already absent.
- `401`, `403`, `429`, `5xx`, timeouts and malformed responses become typed,
  customer-safe `BundleSocialException` values.
- No provider payload or API key is exposed in UI errors or logs.
- Automated tests use `Http::fake`; no public publishing occurs.

## Live non-destructive smoke result

Using the configured development key:

- API configured: yes
- `GET /api/v1`: successful; response keys `status`, `createdAt`, `note`,
  `platforms`
- `GET /api/v1/team/?offset=0&limit=10`: authenticated successfully; 14 total
  teams, 10 returned on the first page
- Writes performed: none
- Teams created/deleted: none
- OAuth sessions initiated: none
- Posts published: none
