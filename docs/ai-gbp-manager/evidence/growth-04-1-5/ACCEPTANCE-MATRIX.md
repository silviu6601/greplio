# GROWTH-04.1.5 acceptance matrix

Statuses are implementation/test/live verification only. Independent acceptance is recorded separately.

| # | Requirement | Status | Evidence |
| --- | --- | --- | --- |
| 1 | Investigate and plan before editing | Done | INVESTIGATION-AND-PLAN.md |
| 2 | Reconcile the previous paid run against provider records | Done | PREVIOUS-TASK-RECONCILIATION.md |
| 3 | Establish the exact cause of the keyword failures | Done | PROVIDER-STATUS-AND-REQUEST-EVIDENCE.md (`50301`) |
| 4 | Queued collection is genuinely asynchronous and survives restarts | Done; live | BEFORE-AFTER-COLLECTION-ARCHITECTURE.md, scheduled recovery observed live |
| 5 | Task identity separated from run identity; dedupe without blocking fresh runs | Done; tested | `DataForSeoPurchaseLedgerTest` |
| 6 | Recurring measurement integrity (demand states, market change, declined eligibility) | Done; tested | `KeywordLifecycleTest`, `KeywordRelevanceService` |
| 7 | International category edge cases | Done; tested | INTERNATIONAL-REGRESSION-MATRIX.md |
| 8 | Provider geography and localized discovery | Done; tested | `DataForSeoClientTest`, live payloads (RO/Iași/ro, location_code 1011828) |
| 9 | Connected-business architecture without ProspectReport dependency | Partial (documented) | See below |
| 10 | Cost policy: no new limits, recover before re-buying | Done | COST-RECONCILIATION.md |
| 11 | DeepSeek Flash policy untouched | Done | no model/provider/prompt/routing change |
| 12 | Deploy and real DEV verification | Done | dev-walkthrough (9 screens × 4 widths, 0 errors) |
| 13 | Fresh real provider cycle with recovery | Done; Google Ads keyword expansion blocked by 50301 | FRESH-CYCLE.md, ledger |
| 14 | Independent acceptance and delivery | Independent review complete; findings fixed | independent-review.md |

## Open items

- Full decoupling of recurring intelligence from the internal `ProspectReport` evidence carrier remains
  the documented follow-up; the connected business already starts research from its Business Twin identity.
- Google Ads keyword datasets (`keywords_for_keywords`, `keywords_for_site`) are unavailable at the
  provider (`50301`), so fresh keyword expansion is the documented live-verification blocker.
- Admin credential for an authenticated Provider Operations browser pass (page implemented and its query
  verified via the ledger; no admin credential is available to this implementer).
