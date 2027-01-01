# GROWTH-06.1 final DEV browser results

Tested revision: `ae540476`
Operator: automated browser signed in to https://dev.greplio.com
QA tenant: four explicitly fictional businesses; no customer review action was performed.

Final result: **23 passed, 0 failed** across 11 screens and 44 viewport captures at 1440,
768, 390 and 320 px, plus preview and post-action captures.

Verified interactions:

- Home notification opens the exact prepared content record.
- A record from another location is not shown under the selected business.
- Preview displays the generated text.
- Edit, save and reload persist the owner's change.
- Approve privately persists without an external Google publication request.
- Decline persists and resolves its notification.
- Postpone persists as Postponed after reload.
- Notification counts and Home content agree with the same underlying record state.
- No console error, page error, horizontal overflow, failed application request or matching
  Google publication request occurred.

The machine-readable checks, paths and screenshots are in
`dev-walkthrough/walkthrough.json`. Image-capable visual acceptance remains NOT RUN and is
not inferred from these functional checks.
