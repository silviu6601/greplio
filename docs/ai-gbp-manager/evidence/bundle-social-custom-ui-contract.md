# bundle.social Google Business custom UI contract

Verified: 2026-12-01.

Sources:

- https://info.bundle.social/api-reference/connect-social-accounts/custom-ui-flow
- https://info.bundle.social/api-reference/connect-social-accounts/callbacks
- https://info.bundle.social/api-reference/connect-social-accounts/channel-management
- https://api.bundle.social/swagger-json

## Direct authorization

`POST /api/v1/social-account/connect` is the current documented custom UI
endpoint. The required body is:

```json
{
  "type": "GOOGLE_BUSINESS",
  "teamId": "<isolated provider team>",
  "redirectUrl": "<Greplio callback URL>"
}
```

The response is `{ "url": "..." }`. Greplio validates that the returned URL is
HTTPS on `accounts.google.com` before redirecting the customer.

Live qualification used a temporary isolated team. The endpoint returned a URL
on `accounts.google.com` at `/o/oauth2/v2/auth`; no Google consent was submitted.
The temporary team was deleted after the check.

## Callback and reconciliation

Bundle.social appends documented success or error parameters to `redirectUrl`.
Greplio treats callback parameters only as signals. It always calls
`GET /api/v1/social-account/by-type?teamId=...&type=GOOGLE_BUSINESS` and verifies:

- the account belongs to the isolated team;
- the account type is `GOOGLE_BUSINESS`;
- any selected `externalId` matches exactly one authorized channel.

Error handling covers `google-business-callback`,
`google-business-not-enough-permissions`, canceled authorization and expired
attempts.

## Channel selection

`POST /api/v1/social-account/set-channel` accepts `type`, `teamId` and
`channelId`. For Google Business Profile, Greplio shows authorized channels in
its own focused page, submits the selected channel, then re-verifies the returned
account and `externalId` before importing the local location.

## Authorization-copy investigation

`POST /api/v1/social-account/copy` documents `GOOGLE_BUSINESS` in
`socialAccountTypes`, and the current `resetChannel` description includes Google
Business. Greplio did not implement authorization reuse because safe acceptance
also requires controlled evidence for copy behavior, channel independence,
disconnection coupling, token refresh/revocation, provider limits and cleanup.
No experiment was run against an existing working Google connection.

## Hosted flow

The hosted flow remains documented by bundle.social, but Greplio does not call
`create-portal-link` and exposes no competing connection option. The normal path
uses direct authorization.
