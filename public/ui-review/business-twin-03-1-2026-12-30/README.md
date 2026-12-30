# GREPLIO-BUSINESS-TWIN-03.1 (30 December 2026): not complete

On DEV. The accuracy defects are fixed and checked signed in as the business owner. Three acceptance items are
still open (below). Start revision `417e623d`, branch `feature/customer-dashboard`. No database migration.

## Before and after, location 106

| Defect | Before | After |
|---|---|---|
| Services | fact `services` = `["Teeth whitening"]` (a category suggestion); AI: "only one service listed (Teeth whitening)" | configured 0, suggestion 1, unconfirmed; AI counts 0 |
| Phone | `listingFromFacts()` returned `phone: null`; AI: "primary phone are unknown" | AI states the phone is verified and matches the public listing |
| Review total | provider `reviews_count: null` stored as `provider_total: 0` | "0 received. The total number of reviews is not known." |
| Opportunities | Home showed four; "See all" showed only "Start your first analysis" | Home and Opportunities list the same three |
| Questions | 12, specialised accessibility prominent | 10: services, weekend hours, booking, description, photo first |
| AI runs | no view; drafts not recorded | AI runs tab; draft runs recorded, including zero drafts |

## Requirements

Tests are `tests/Feature/BusinessIntelligenceAccuracyTest.php` (A) and `BusinessTwinTest.php` (T).

| ID | Requirement | Proof | Status |
|---|---|---|---|
| SVC | Suggested is never configured | A, DEV JSON and analysis | Done |
| CTX | One classified context; owner answers survive | A, DEV | Done for assessment and reply drafts. Other AI features still read the profile directly (configured services only) |
| AI | Contradicting statements removed | A | Done, text heuristic, English only. The live run had nothing to remove |
| REV | Unknown is not zero; depth 100/10/20 | A, T, DEV | Done |
| SCH | Per-operation retry, caps, unknown never resent, DST | A, T | Code done. **Automatic run not yet observed** |
| SUB | Subscription eligibility | A | Setting exists, **off**: location 106 is not subscribed |
| IMP | Exact import, 409, rate reset, allowance-aware size | A, `CustomerDashboardTest` | Tests only. No live reviews |
| RPL | Drafts from permitted context, never published | `reply-evaluation.json`, A | Model evaluated on invented inputs. **No live connected review** |
| REC | Stable identity, decision kept, location scoped | A, DEV `decision.json` | Done. "Draft prepared" state is unused; approved and verified states not exercised live |
| UX | Profile review and local research separated | DEV screens | Done |
| ADV | Successful observations, next run, durations, AI runs, readable hours; supplier originals for administrators only | DEV (owner) | **Administrator view not browser tested** |
| RET | Stale connected reviews deleted after 30 days | A | Partial, see `BUSINESS-TWIN.md` |
| ISO | Another workspace's business | DEV 404, A | Done |

## Real runs on DEV

One "Refresh now" (trigger `manual`): six operations completed; analysis by `deepseek-flash`, 3 recommendations.
The public listing answer was the one already bought that day; one review task was billed ($0.00075).
The reply model was run twice on eight invented reviews inside a rolled-back transaction (about $0.0034 in all).
The first run found three defects, now fixed: English reviews answered in Romanian, an empty answer at the token
limit, and a healthcare reply that confirmed the treatment.

Sanitized real input and output: `ai-analysis.json`.

## Tests

Full suite: 1445 passed, 8571 assertions. `node scripts/qa-surfaces.mjs`: 112 page loads, 0 problems.
Browser: `scripts/qa-business-twin-031.mjs` at 1440, 768, 390 and 320; the only errors are the intended 404.
Screens showing the clinic's phone number are left out and the text results are redacted.

## Still open

1. **Automatic daily run.** First expected 31 December 2026, 05:22 Europe/Bucharest. Today's `daily` runs
   cannot be shown to be scheduler-started, so they are not offered as proof.
2. **Live review ingestion and reply drafts** need an authorized business that has reviews (owner action).
3. **Administrator diagnostics** need an administrator sign-in for QA.
4. Owner decisions: require a subscription for daily collection; how long public review content may be kept
   (DataForSEO, bundle.social and AI processor terms).
