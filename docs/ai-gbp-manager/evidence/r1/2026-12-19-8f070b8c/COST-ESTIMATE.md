# Minimum fresh validation cost estimate

Estimate only. No new paid calls were executed.

## Three complete fresh audits

Proposed: one previously unseen US plumber, one previously unseen US HVAC
business, one previously unseen business from another industry.

## Expected DataForSEO operations per audit

| Operation | Config estimate | Quantity | Subtotal |
|---|---|---:|---:|
| Exact business detail | `$0.0054` | 1 | `$0.0054` |
| Review sample | `$0.00075` per 10 reviews | 5 blocks | `$0.00375` |
| Google posts | `$0.00225` | 1 | `$0.00225` |
| Maps search per keyword | `$0.0020` | 3 | `$0.0060` |
| Keyword + search volume | `$0.05` + `$0.09` | 1 | `$0.14` |
| Geographic grid | `$0.0020` per point | up to 147 | `$0.294` |
| Competitor enrichment | `$0.0054` | up to 8 | `$0.0432` |
| DataForSEO subtotal | | | about `$0.4946` |

The public discovery search itself uses the selected listing identity and is
estimated at `$0.0120`.

## Expected AI operations per audit

AI is governed by per-operation caps through the Admin AI Brain. Historical
completed reports recorded roughly `$0.004–$0.011` estimated AI cost per
audit; a conservative planning allowance is `$0.02–$0.10` per audit.

## Totals

| Item | Estimate |
|---|---:|
| One complete fresh audit | about `$0.52–$0.60` |
| Three complete fresh audits | about `$1.56–$1.80` |
| Reasonable maximum additional expenditure | `$5.00` |

The `$5.00` maximum allows for retries, failed points, worst-case
reservations and an unfamiliar-business edge case without approaching the
remaining internal validation authorization. It is separate from the
`$95.260560` already settled and the `$98.108960` currently committed.

## Required authorization

- Keep `PROSPECT_PROVIDER_RIGHTS_CONFIRMED=true`.
- Keep public and internal budgets on their separate limits.
- Use the normal public no-login flow for the three public audits, with
  `PROSPECT_DEV_INTERNAL_VALIDATION=false`.
