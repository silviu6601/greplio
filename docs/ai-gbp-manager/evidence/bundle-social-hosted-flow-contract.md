# bundle.social hosted onboarding contract

> Historical. The normal Greplio path now uses direct Google OAuth from the
> bundle.social Custom UI Flow. See `bundle-social-custom-ui-contract.md`.

Verified 2026-11-30 from the current official hosted-flow, callback, channel-management and API reference pages.

## Hosted flow ownership

The hosted portal owns provider account selection, OAuth and business-location selection. Greplio must not repeat the location picker when the portal returns a verified target.

`POST /api/v1/social-account/create-portal-link` is restricted to:

```json
{
  "socialAccountTypes": ["GOOGLE_BUSINESS"],
  "maxSocialAccountsConnected": 1,
  "showModalOnConnectSuccess": false,
  "goBackButtonText": "Return to Greplio",
  "hidePoweredBy": true,
  "hideLanguageSwitcher": true
}
```

The provider returns users to `redirectUrl`. Disabling the success modal avoids asking whether they want to connect more accounts, while the configured back-button text provides a clear manual return action if needed.

## Selected business identity

The account response exposes `externalId`. Channel management documentation confirms it is the selected publishing target and that it matches one entry from `socialAccount.channels`.

Greplio therefore accepts an automatic selection only when:

1. The account type is `GOOGLE_BUSINESS`.
2. The returned `teamId` exactly matches the isolated team stored for the pending/local location.
3. `externalId` is non-empty.
4. Exactly one returned channel has `channel.id === externalId`.
5. For reconnect, that ID matches the existing local Google location identity.

No first-channel fallback, name-only inference or callback query parameter is accepted as proof.

## Callback behavior

- Verified target present: complete locally, protect against duplicates, clean the pending onboarding, and return to the locations page with inline success.
- Missing/ambiguous target: keep the pending setup and show the radio-selection fallback.
- Different target on reconnect: reject the replacement and keep the original identity.
- Repeated callback after completion: redirect to locations without creating another location.

## Provider limitation

The hosted flow ultimately depends on provider OAuth consent. The application can request automatic return after success, but a live end-to-end consent/return still requires the approved Google account owner to complete Google’s consent screen.
