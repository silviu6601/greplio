# DataForSEO expenditure: forensic report (27 December 2026)

Source: the provider's own `id_list` history and `user_data`, both free. No measurement was bought for this report.

## Reconciliation

| Item | USD |
|---|---|
| Total deposits | 151.00 |
| Balance on 27 December | 49.99 |
| Lifetime spend | 101.01 |
| Itemized by the provider, 28 November to 25 December (24,669 tasks) | 70.95 |
| Older than the 30-day history: cannot be itemized | 30.06 |

| Endpoint (itemized window) | Tasks | USD |
|---|---|---|
| Google Maps, live | 22,738 | 45.48 |
| Google Ads keyword volume | 160 | 14.40 |
| Business information, live | 918 | 4.96 |
| Labs keyword ideas, suggestions, related | 325 | 4.97 |
| Reviews and posts | 374 | 0.97 |
| Everything else | 154 | 0.17 |

Cross-check of the Maps figures for 14 to 25 December: 18,194 tasks, $36.39, 3,181 repeats (388 the same day, 196 within an hour, at most 14 of one request). The independent figures given were 17,690, $35.38, 3,109, 378, 191 and 11.

## Where it went

Maps tasks were matched to Greplio reports by their coordinates (`maps-by-business.txt`). Largest: Downtown Dental $5.16, La Umbrelute $4.04, the handyman benchmark $3.60, Chicago Music Exchange $3.29, Godfrey Hotel $3.12. The heaviest days were 18 December ($21.32), 25 December ($11.41) and 12 December ($6.80): repeated regeneration of benchmark reports during development.

Traffic not made by the current code: 143 tasks ($0.08) on 28 and 29 November from the Greplio codebase replaced on 30 November. `dentalpostify-dev` and `dentalpostify-openai-baseline` hold the same provider login; no task in the window could be identified as theirs, and none can be ruled out by a tag because nothing was tagged.

## Root causes

| ID | Cause | Basis | Evidence |
|---|---|---|---|
| RC1 | A grid was stored only when all its points returned, and cached only when none failed. One failed point, or a killed job, meant buying all 100 again. | Code, before this change | 127 identical grids bought more than once, 280 extra purchases, $8.17 (how many followed a failure is not recorded) |
| RC2 | Nothing durable recorded a purchase. The only reuse was a 24-hour cache keyed to one business, lost with the cache. The same point for another business or a later rerun was bought again, and raw results were discarded. | Code | All exact repeats: 6,597 tasks, $18.66 |
| RC3 | Keyword volume costs a flat $0.09 per call for up to 1,000 keywords. Calls averaged 13 keywords and repeated the same ones. | History | 2,080 keyword-city lookups, 774 distinct; 160 calls where 29 would cover one per city per day |
| RC4 | A queued task's identifier was not stored; if polling failed, the task was bought again. | Code | Not measurable |
| RC5 | The same benchmark businesses were regenerated across package iterations. | History and reports | See "Where it went" |
| RC6 | Jobs that died left paid work with nothing to show. | Ledger | 7 grid reservations never settled, $3.02 reserved |
| RC7 | Every Maps point used Live mode at $0.002 (Standard is $0.0006). | History | $45.48 live against $13.64 at Standard list price |

## Avoidable spend (do not add these together; they overlap)

- Clearly avoidable: identical requests repeated the same day, $10.51.
- Upper bound for exact repeats with 28-day reuse: $18.66. Some later repeats may have been intended new measurements.
- Keyword volume batching: up to $11.79.
- Standard instead of Live: up to $31.84. This is a choice of mode, not a defect, and is not yet validated.

## Internal ledger

Since 2 December the ledger holds $63.48 as provider-reported and $15.79 as estimates, against $70.95 charged. At least $7.47 has no reported cost in the ledger. See `reconciliation-by-day.csv`. Report id, job id, retry number and execution mode cannot be recovered per historical task: no task identifier was stored.

## Corrections made

- Emergency stop: `DATAFORSEO_SPENDING_PAUSED` (on in DEV now) and the administrator's "Pause new scans".
- One durable record per chargeable request (`provider_purchases`), claimed under a unique key before sending. Identical requests are answered from it across businesses and reports for 28 days (listing data: 1 day).
- Each grid point is kept as soon as its group returns; a resume buys only missing or refused points.
- Queued task identifiers are stored; unfinished tasks are fetched, not bought again.
- A request with no answer is held, not retried. `dataforseo:spend --reconcile` settles it against the provider history.
- At most 3 attempts a day per request; an empty balance stops submissions for an hour.
- Safeguards: $4 per report and $10 per day by default; hourly balance and spend alerts in the log; a 30-day estimated-versus-actual table in the administrator's Prospect Intelligence page.
- Requests are tagged `greplio:{environment}:report:{id}`.
- `growth-report:generate {id} --estimate` states the most a job can cost.
- Rendering and reassessment buy nothing. Automated tests have no provider credentials.

Not done: alerts go to the log only (no email); Standard mode is built but not the default; keyword selection was not narrowed; provider and Google retention terms for reused results are unverified.

## Proof (tests/Feature/DataForSeoPurchaseLedgerTest.php and GrowthReportTest.php)

| Required | Test |
|---|---|
| 1, 6 Rendering ten times buys nothing | rendering a report again and again buys nothing |
| 2 Concurrent identical requests, one workload | a request already claimed by another worker is not sent; identical search bought once |
| 3, 5 Restart does not rebuy; task recovered | a queued task is fetched after a restart; queued search fetched later; reconciliation recovers a task |
| 4 Partial grid buys only missing points | a partly completed grid buys only the refused point again |
| 7 Insufficient balance stops | an empty balance stops further submissions |
| 8 No unlimited retries | an unanswered request is held; a search that keeps failing stops being sent |
| 9 Estimates against charges | ledger sums checked against provider-reported cost in the tests above; live reconciliation awaits the first real purchase |
| 10 No live calls in tests | credentials are blank in phpunit.xml |

Full suite: 1,288 passed. The tests simulate the provider and a second worker; they do not run two real processes.

## Expected cost and remaining closure

A new report at most: about $2.30 Live, $0.76 Standard (8 searches, 3 wider areas, volume and listing).

| Report | Live | Standard |
|---|---|---|
| Handyman | 1.29 | 0.45 |
| Plumber | 1.36 | 0.47 |
| Dental | 3.09 | 0.99 |
| Barbecue | 1.89 | 0.63 |
| Music shop | 2.29 | 0.75 |
| Hotel | 1.70 | 0.57 |
| Auto repair | 2.29 | 0.75 |
| Bakery | 1.58 | 0.54 |
| Florist | 2.29 | 0.75 |
| Veterinary | 2.30 | 0.76 |
| **Total, at most** | **20.08** | **6.66** |

Most of it is re-measuring at the new radius by business type. The $10 daily safeguard would spread a Live run over three days.

## Before any bulk measurement (owner approval needed)

1. Apply the one new migration to DEV. Until then paid calls cannot run.
2. A paid comparison of Live and Standard: one keyword at 20 points each way, about $0.052. Compare positions, coverage and delay.
3. Choose the mode, then lift the pause and run the closure.

No production deployment. No production Greplio service was found on this server, and none was touched elsewhere.

## Addendum, later on 27 December 2026: status of the incident

- **Closed for prevention on DEV:** the purchase ledger is applied, concurrent workers were tested, and a paid test of 50 requests matched the provider balance and task list exactly. "Migration not applied" above is out of date.
- **Not closed for history:** $30.06 of deposits minus itemised spend still cannot be itemised (the provider keeps 30 days), and the $7.47 ledger gap stands. Past spend is not claimed as reconciled.
- **Unnecessary against legitimate:** repeats on the same day or within an hour are duplicates with no business reason. Later repeats may have been intended new measurements and cannot be told apart from the record. From now on a deliberate re-measurement carries a period label.
