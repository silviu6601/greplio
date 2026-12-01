# Google onboarding simplification

Date: 2026-11-30. Branch: `refactor/ai-gbp-manager`.

> Superseded for the normal connection path by `CUSTOM-OAUTH-ONBOARDING.md`
> (2026-12-01). Retained as historical evidence for the provider-first hosted
> flow that preceded direct Google authorization.

## Research findings

Reviewed:

- SaaSykit styling and panel documentation
- Filament 5 focused layouts, form, action and component documentation
- Current bundle.social hosted-flow, callback, channel-management, portal-link and account API documentation
- GOV.UK question, radio, button and confirmation guidance
- Nielsen Norman Group guidance on cognitive load and progressive disclosure

Applied:

- The provider owns Google OAuth and its business-location picker.
- Greplio must not repeat a selection already made in the hosted portal.
- `socialAccount.externalId` is the selected publishing target and must map to exactly one entry in `socialAccount.channels`.
- Missing, ambiguous or mismatched targets use the native radio fallback.
- One primary action stays visible in a shared fixed bottom action area with safe-area clearance.
- Frequent location tasks stay visible; less frequent or destructive actions use a labelled contextual menu.

## Actual provider investigation

The live preserved-account response was inspected with remote IDs hashed:

- Account type: `GOOGLE_BUSINESS`
- Returned team matched the isolated team stored locally.
- `externalId` was present.
- Two channels were returned.
- Exactly one channel ID matched `externalId`.
- That same channel ID matched the locally stored Google location ID.
- `providerPageId` was empty and was not used.
- Selection was not inferred from the business name or first array position.

## Step ownership

| Step | Required owner | Customer interaction |
| --- | --- | --- |
| Start location setup | Greplio | Click `Add location` |
| Create isolated team and hosted URL | Greplio | Click `Connect Google` |
| Google login and consent | Google via bundle.social | Sign in and allow access once |
| Business-location picker | bundle.social hosted UI | Select the business once |
| Return to Greplio | bundle.social `redirectUrl` | No additional Greplio selection on success |
| Account, team and selected-target verification | Greplio + bundle.social API | None |
| Local location/access creation and inline confirmation | Greplio | None |

The tenant/sidebar and unrelated dashboard UI are removed from the focused authorization step through Filament's native simple layout.

Evidence:

- `evidence/bundle-social-external-id-mapping.json`
- `evidence/bundle-social-hosted-flow-contract.md`

## Flow comparison

Previous Greplio-specific actions:

1. Add location.
2. Connect Google.
3. Select the same business again in Greplio.
4. Confirm with `Add selected location`.
5. Leave the separate success page with `Go to your locations`.

Current happy path:

1. Add location.
2. Connect Google.
3. Sign in, consent and select the business once inside bundle.social.
4. Greplio verifies the returned account/team/`externalId`, imports the exact channel and returns directly to the locations page with inline confirmation.

Result: Greplio-specific actions dropped from 5 to 2, and the customer selects the business once instead of twice. A fallback Greplio selection is shown only if the provider-selected target cannot be verified.

## Safety

- The callback never trusts a query parameter as proof of selection.
- Each hosted-flow return uses a random, session-bound, one-time callback attempt. Missing, replayed or cross-record attempts are rejected before provider reconciliation.
- Automatic completion requires the expected Google account type and exact isolated team.
- `externalId` must uniquely match one provider channel.
- Reconnect requires the verified channel to match the existing local Google identity.
- Explicit reconciliation marks a previously connected location as needing attention when the remote account is missing or no longer uniquely matches the stored Google identity.
- Duplicate locations remain blocked transactionally.
- Repeated callbacks do not create another location.
- Disconnect preserves the stable Google identity for safe reconnect.
- Canceled or incomplete authorization creates no permanent location.
- No public Google Business Profile content is modified.

## Visual behavior

- Focused pages use the native Filament simple layout without the customer sidebar.
- Primary actions are in a shared fixed bottom action area on mobile and desktop.
- Content reserves clearance so the action area cannot cover fields, errors or long lists.
- Locations use standard dashboard width rather than the onboarding reading width.
- Business names use the existing 18px scale in bold; provider addresses are normalized before display.
- Location management uses a full-width mobile `Manage location` button with settings and chevron icons.
- Native Filament dropdown flip/shift/teleport handling keeps menus in the viewport; ordinary management and destructive actions use separate menu groups.
- Connection success is shown inline with a concise first-person message and a dismiss control.

## Evidence

Before:

- `screenshots/before-welcome-desktop-1440.png`
- `screenshots/before-welcome-mobile-390.png`
- `screenshots/before-onboarding-desktop-1440.png`
- `screenshots/before-onboarding-mobile-390.png`
- `screenshots/before-connect-google-desktop-1440.png`
- `screenshots/before-locations-desktop-1440.png`

After:

- `screenshots/design-desktop-1440-add-location.png`
- `screenshots/design-mobile-390-add-location.png`
- `screenshots/design-desktop-1440-business-selection.png`
- `screenshots/design-mobile-390-business-selection.png`
- `screenshots/design-desktop-1440-locations.png`
- `screenshots/design-mobile-390-locations.png`
- `screenshots/design-desktop-1440-locations-actions.png`
- `screenshots/design-mobile-390-locations-actions.png`
- `screenshots/phase2-preserved-ux-*.png`

The browser audit also covers 320, 390, 768 and 1440 px, short mobile height, keyboard radio selection, action visibility before and after scrolling, and light/dark surfaces.

## Verification boundary

Mocked HTTP tests cover exact `externalId` mapping, missing-target fallback, incorrect-target rejection, automatic completion, duplicates, repeated callbacks, reconnection, cancellation and provider failures.

Controlled live verification covers provider authorization initiation and cleanup. A fresh Google consent and real callback return still require the approved account owner to complete Google’s consent screen.

Final local/isolated results:

- PHPUnit: 500 passed, 1,921 assertions.
- Chromium: 59 views, 67 interactions, zero overflow, console errors, page errors or CSP violations.
- Persistent primary-action checks passed before and after scrolling at 320, 390, 768 and 1440, plus a 390×500 short-height approximation.
- Preserved-account deployed UX audit: 12 views and five interactions, zero issues.
