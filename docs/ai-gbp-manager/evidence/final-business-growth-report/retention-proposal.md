# Proposal: 90-day retention for claimed free-account reports

Status: proposal for the owner. Nothing below is implemented; current retention is unchanged.

## Today (DEV)

- Public link: 14 days (`report_ttl_days`).
- Collected data: 30 days (`provider_content_retention_days`). `prospect-intelligence:purge` then clears the report data, files, drafts, provider results and non-suppressed contacts.
- A report saved to an account stays readable by that account until the 30-day date.

## Proposed

- New setting `claimed_report_retention_days`, default 90, counted from claiming. Unclaimed reports keep 14 and 30 days.
- On claim, move `retention_expires_at` of that report to the later of its current date and claim date plus 90 days. The public link still ends at 14 days.
- Paying accounts: keep each assessment while the subscription is active, then 90 days after it ends.
- Owner deletion: an account holder can delete a saved report at once. Account deletion removes it.

## Impact and what must happen first

- Deletion: collected public data, including review text and reviewer names, is held up to 60 days longer for claimed reports.
- Provider terms: whether the data provider and Google content rules allow 90 days is **not verified**.
- Privacy policy: it says data is kept "only for as long as is necessary" and names no period. It should state 14, 30 and 90 days, the deletion right and the paying-account rule. Legal review is the owner's.
- Existing reports: apply only to claims made after the change.
