# Cost reconciliation

All amounts USD, read from `provider_purchases` and the provider's own free `id_list` records.

## `growth-04-1-4-fresh` (interrupted run)

| Item | Local before | Provider actual | Reconciled |
| --- | --- | --- | --- |
| 43 Maps tasks × 0.0006 | 0.0258 | 0.0258 | 0.0258 |
| 2 autocomplete × 0.002 | 0.0000 | 0.0040 | 0.0040 |
| 4 Google Ads keyword requests (50301) | 0.0000 | 0.0000 | 0.0000 |
| **Total** | 0.0258 | **0.0298** | **0.0298** |

Reservation: one interrupted geo-scan reservation (`reserved_usd 0.0180`, 9 points) was settled to the
actual Maps charge `0.0054`.

## `growth-04-1-5-fresh` (authorized fresh cycle, this package)

| Endpoint | Count | Status | Charged |
| --- | --- | --- | --- |
| Maps `task_post` | 27 | completed | 0.0162 |
| `my_business_info/live` | 4 | completed | 0.0216 |
| `my_business_updates/task_post` | 3 | completed | 0.0045 |
| `autocomplete/live/advanced` | 1 | completed | 0.0020 |
| `keywords_for_keywords/live` | 1 | failed 50301 | 0.0000 |
| `keywords_for_site/live` | 1 | failed 50301 | 0.0000 |
| **Total** | 37 | | **0.0443** |

Estimated for the run: 0.04455. No new spending limit was created; the run used the existing
owner-approved ledger, the `--max-usd 1.00` execution ceiling and the per-run safeguards.

## Reservations and unknown amounts

- Unresolved reservations: none (the one interrupted reservation above was settled).
- Unknown amounts: none; every charged request is matched to a provider `id_list` cost.
