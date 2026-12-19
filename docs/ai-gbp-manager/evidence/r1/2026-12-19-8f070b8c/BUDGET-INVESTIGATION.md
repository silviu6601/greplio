# Read-only budget investigation

Investigation date: 2026-12-19. No budget caps, usage records, reservations
or settings were changed for this investigation.

## Reported `$98.08896`

The earlier `$98.08896` equals the old aggregate `prospect_usage_days` rollup:

```text
settled actual spend    $95.260560
active reserved amount  $  2.828400
sum                     $98.088960
```

That rollup mixed public and internal-validation reservations. It was not a
public-only figure and it was not an actual billed amount.

## Current reservation accounting

The current committed-spend calculation reads `prospect_budget_reservations`
and separates public and internal categories:

| Scope | Settled actual | Active reserved | Ambiguous | Committed |
|---|---:|---:|---:|---:|
| Public | `$1.209832` | `$0.020000` | `$0.000000` | `$1.229832` |
| Internal validation | `$94.050728` | `$2.822400` | `$0.006000` | `$96.879128` |
| Total | `$95.260560` | `$2.842400` | `$0.006000` | `$98.108960` |

## Provider cost events

| Provider | Cost type | Count | Amount |
|---|---|---:|---:|
| DataForSEO | provider reported | 2,780 | `$44.484970` |
| DataForSEO | reserved worst case | 124 | `$10.393650` |
| Greplio AI | provider reported | 655 | `$18.381940` |
| Greplio AI | reserved worst case | 22 | `$22.000000` |

Provider cost events total `$95.260560`, matching settled reservation actuals.

## Answers to the review questions

1. Why recorded usage exceeded the `$56` public cap: the old rollup counted
   internal validation and public reservations together. Public committed
   usage is actually `$1.229832`, far below `$56`.
2. Does internal validation contribute to public committed usage: after the
   category-aware fix it does not. The historical `$98.08896` did mix them.
3. Is the reported committed amount actual billed spend: no. Settled actuals
   are `$95.260560`; the reported figure adds `$2.828400` of active
   reservations, and some settled rows are worst-case reservation values
   rather than provider-confirmed invoices.
4. Are reservations counted correctly now: yes for the public/internal
   split. Settled rows contribute actual when present, otherwise reserved.
   Active and ambiguous rows contribute reserved. Public and internal limits
   are now checked against their own category sets.
5. Did budget configuration change over time: yes. `.env` still contains
   `PROSPECT_DAILY_COST_LIMIT_USD=10.00` and
   `PROSPECT_TOTAL_COST_LIMIT_USD=56.00`, but the admin configuration
   database currently overrides them to `$100,000.00` daily and
   `$1,000,000.00` total, recorded by the prior owner-authorized commits.
   Internal validation limits remain `$20.00` daily and `$100.00` total.
6. Remaining internal authorized testing capacity: public committed today is
   `$0.00`; internal committed today is `$0.00`. Internal total committed is
   `$96.879128`, leaving about `$3.12` of the configured `$100.00` total
   authorization and the full `$20.00` daily authorization available today.
   Public has effectively unlimited development headroom under the current
   database configuration.
7. Safe testing: use `PROSPECT_DEV_INTERNAL_VALIDATION=false` so the public
   flow stays on public limits; internal benchmark runs stay behind
   `ProfileAuditBenchmark` and `profile_audit.internal_benchmark` controls.
   Keep per-operation caps, provider rights confirmation and real-money
   production safeguards unchanged.
