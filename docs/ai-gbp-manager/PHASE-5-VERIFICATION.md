# Phase 5 Verification

Date: 2026-12-02. Branch: `refactor/ai-gbp-manager`.

## Acceptance result

Greplio retrieved the preserved connected profile through documented
bundle.social Business Profile endpoints, separated supported, empty,
restricted and unavailable capabilities, generated a conservative profile audit,
created one exact description proposal, and completed a signed mobile approval.

No Google profile write was made. Harbor & Bean Coffee Co. has not authorized a
specific public execution.

## Preserved business

- Location ID: `72`
- Business: Harbor & Bean Coffee Co.
- Google location:
  `accounts/113955601912219533478/locations/9074792219385707227`
- Address: `123 W Lake St, Chicago IL 60601, US`

## Actual bundle.social capabilities

Observed:

- title, category, address, open status and metadata;
- regular hours response;
- one exterior photo;
- 102 available attributes for the category and US/English context;
- no current attributes set;
- current category validated as `categories/gcid:coffee_shop`;
- service-list and food-menu resources returned without items;
- service-list edit capability was not confirmed;
- food-menu capability was reported as available;
- search-keyword performance returned Google `403`;
- description, website, primary phone, secondary categories and special hours
  were not set;
- category filter `coffee` returned provider `400`; category pagination and exact
  current-category validation worked.

The integration matrix is in `evidence/phase5-bundle-social-profile.json` and
`integrations/README.md`.

## DataForSEO

The live contract accepted a resolved DataForSEO location code for Chicago, not
the authorized Google resource ID or name-only lookup.

One candidate was returned, but it represented a different public business and
did not satisfy the identity rules. It was not attached to the location. The
last evidence snapshot is therefore:

- status: unavailable;
- identity match: unresolved;
- candidates: 1;
- provider-reported cost: `$0.0054`.

The exact public candidate is not merged into Greplio business facts.

## Profile audit

Audit `2584cb0d-e46e-4bef-970a-3e7416abcb81` completed conservatively with
prompt v1 and active profile knowledge v2.

Plan v5 is active. It contains:

- an exact description proposal, approved by the preserved customer;
- opening-hours confirmation required before a change;
- primary-phone confirmation required;
- website confirmation required;
- category and existing exterior media classified as already acceptable;
- no unsupported search-keyword or service-list edit presented as missing.

The AI provider returned a valid complete structured recommendation in a
controlled diagnostic call, but intermittently returned empty or schema-invalid
output for the full request. Paid attempts stopped at an observed estimated and
worst-case test total of `$0.128319`; the production path completed through a
conservative deterministic fallback and does not claim AI success.

## Customer approval

The description request showed:

- current: Not currently set;
- proposed: “A neighborhood coffee shop serving coffee and baked goods.”;
- Approve / Request changes;
- one persistent teal submit action.

The preserved customer approved through the signed mobile request. GET did not
approve. The request completed, the exact proposal is `approved`, and the
provider value was unchanged at approval time.

An approved “Apply approved change” control is visible to platform
administrators but was deliberately not clicked.

## Safety and negative paths

Automated tests verify:

- public identity match requires strong corroboration and ambiguity stays
  unresolved;
- unknown/stale facts block execution;
- stale approval does not authorize;
- permission revocation invalidates approval;
- request-changes does not authorize execution;
- stale execution never calls the write client;
- updated provider value must match read-back before success is claimed;
- repeated provider/callback-like operations remain idempotent;
- email opt-out, quiet-hour handling, reminders and cancellation are bounded;
- provider content retention honors maximum 30-day storage.

## Browser verification

`evidence/phase5-browser-audit.json` records 16 final-state views across
320/390/768/1440:

- customer profile growth plan;
- completed approval request;
- admin operational profile view;
- Admin AI Brain profile intelligence.

Final audit: zero overflow, console errors, page errors and CSP violations.
Separate live acceptance screenshots retain the pre-approval radio form and the
completed result at mobile width.

## Verification commands

- Full PHPUnit: 564 passed, 2,234 assertions.
- Focused Phase 3/4/5 regression: 60 passed, 260 assertions.
- Pint: passed.
- Composer validation: passed.
- Vite production build: passed; existing large blog-chunk warning retained.
- PHPStan/Larastan: not installed or run, per instruction.

## Remaining limitations

- DataForSEO public identity remains unresolved for this test business.
- The full structured recommendation prompt is intermittently unstable with the
  current DeepSeek model; the deterministic fallback prevents false success.
- The service-list edit capability is not confirmed for this location.
- Search-performance keywords are restricted for this account.
- A real Google write requires a new owner authorization naming the business and
  exact proposed change.
- No webhook is required for this read-only profile audit path.
