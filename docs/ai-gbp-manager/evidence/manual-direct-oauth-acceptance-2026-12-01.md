# Manual direct OAuth acceptance

Date: 2026-12-01.

The approved manual journey was completed with the preserved development
account `tomtoe6600@gmail.com`.

Result:

- Direct Google authorization used `accounts.google.com`.
- The callback completed successfully at `2026-12-01T15:31:43Z`.
- Greplio persisted the connection and created no pending onboarding.
- No duplicate location or provider identity was created.
- No public Google content, review or post was modified.

Verified business identity:

- Name: `Harbor & Bean Coffee Co.`
- Address: `123 W Lake St, Chicago IL 60601, US`

Provider reconciliation remained valid after acceptance:

- Account type: `GOOGLE_BUSINESS`.
- Provider team matched the location's isolated team.
- `externalId` was present and matched exactly one authorized channel.
- The selected provider channel matched the locally stored Google identity.

Remote identifiers are not recorded in plaintext. The selected `externalId`
SHA-256 is recorded in the JSON evidence.
