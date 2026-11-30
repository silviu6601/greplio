# Onboarding and location management UX redesign

Date: 2026-11-30. Branch: `refactor/ai-gbp-manager`.

## Research findings

Sources reviewed:

- SaaSykit styling and panel theme documentation
- Filament 5 form, action, layout and color documentation
- bundle.social API introduction and the verified Phase 2 OpenAPI contract
- GOV.UK Design System question pages, radios, buttons and confirmation pages
- Nielsen Norman Group guidance on cognitive load and progressive disclosure

The redesign applies these findings:

- Split the task into two stages: authorization first, verified selection second.
- Explain what Google authorization does and what happens next before redirecting.
- Ask one question per step and do not preselect a business.
- Use a fieldset and native radios for one-of-many selection, with hints and 44px targets.
- Use one primary action per step. Secondary and postponement actions are neutral.
- Reserve destructive setup cancellation for a confirmed contextual menu action.
- Keep progress, errors and recovery in persistent page content instead of relying on toasts.
- Use a completed-state page that confirms what happened and what the customer can do next.
- Use progressive disclosure in the locations list: frequent next actions remain visible and infrequent management actions move into a contextual menu.
- Use Filament's native focused simple layout during onboarding, without the unrelated customer sidebar.

## Previous flow

- A single card contained connection instructions, status badges, connection and cancellation actions, and later the full business list.
- Every Google business had its own primary-looking action.
- The page showed a manual "I've finished signing in" action before authorization had started.
- Successful selection returned to the dashboard with only a toast.
- Location rows exposed multiple visible management buttons, including destructive actions.

## Current flow

1. **Connect Google** — one full-page step explains authorization, consequences, next steps and disconnect support.
2. **Select business** — the user explicitly chooses one verified Google business from a vertical radio list, then confirms.
3. **Verified success** — Greplio displays the verified business name, address and connection status before the customer continues.
4. **Locations** — a flat list shows status and the relevant next action. Manage access, reconnect, disconnect and remove live in one authorized contextual menu with native confirmations.

## Before and after evidence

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
- `screenshots/design-desktop-1440-location-connected.png`
- `screenshots/design-mobile-390-location-connected.png`
- `screenshots/design-desktop-1440-locations.png`
- `screenshots/design-mobile-390-locations.png`
- `screenshots/design-desktop-1440-locations-actions.png`
- `screenshots/design-mobile-390-locations-actions.png`

The browser audit also captures 320, 768 and 1440 light/dark states.

## Preserved controls

- Tenant and location authorization remain server-side.
- Google identity is verified through bundle.social reconciliation.
- The selected Google channel supplies the location name and address.
- Duplicate Google locations remain blocked by the service and database uniqueness rule.
- Pending setup remains resumable; confirmed cancellation removes the local setup and isolated provider team.
- Manager/viewer restrictions and confirmed removal/disconnect behavior are unchanged.

## Verification boundary

Mocked HTTP tests cover OAuth initiation, callback reconciliation, selection, duplicate rejection, account switching, cancellation, reconnect and disconnect. Real Chromium covers the complete interface flow and layout.

Live preserved-account verification:

- Google authorization initiation redirected to the hosted `bundle.social` flow.
- The pending setup was then canceled and its isolated provider team cleaned up.
- Existing Greplio locations were retained.
- Add location, finish later, resume, contextual cancellation, manage-access visibility, reconnect visibility, and disconnect/remove confirmation cancellation were exercised at 320, 390, 768 and 1440 CSS px.
- No Google consent submission or public post occurred.

Live Google consent and return still require the preserved account owner to choose the approved Google account. No public post or customer tenant data is used in this verification.
