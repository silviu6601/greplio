# BUSINESS-TWIN-03.3: focused reliability closure

Branch `feature/customer-dashboard`. Start `c39349cc`. Final code `9658961f`, pushed and deployed on DEV; Horizon and queue workers restarted.
Tests: 1,493 passed (8,785 assertions). Surface gate: 112 page loads, 0 problems. Pint passed; the project has no
other static analyser. Not independently accepted.

## Defects fixed

| Defect (reproduced) | Cause | Fix |
|---|---|---|
| Website collector accepted 8 of 8 unsafe addresses (IPv6 literal, decimal/hex IPv4, CGNAT, multicast, no DNS) | weak address check, second DNS lookup at fetch | strict check, pinned connection, no proxy, size limit |
| Advice, review themes, drafts and search discovery could name declined work | they did not read the owner's answers | one owner projection |
| "No worthwhile improvements" could show beside open items | screens counted different things | one open state |
| Registry marked unused profile assessment prompts "In use" | version rule too broad | rule matches the code |

## Requirement status

| ID | Requirement | Status | Evidence and limit |
|---|---|---|---|
| S4 | Shared business context | PASS pending review | `BusinessFoundationTest`, `ContinuousIntelligenceTest`; owner correction flow proven by test, not in the browser |
| S5 | Website security and collection | PARTIAL | `WebsiteCollectorSecurityTest`, hostile-content test, real fetch of the QA business's site. Automatic weekly collection not observed: the current reading is fresh until about 6 January 2027 |
| S6 | Unattended daily run | NOT YET DUE | first due 31 December 2026 05:22 Europe/Bucharest; nothing was triggered to imitate it |
| S7 | Live review workflow | BLOCKED | the connected business has no reviews; a connected business with reviews is needed |
| S8 | AI evaluation (OC-06) | PARTIAL | below |
| S9 | Draft-only tasks | PENDING OWNER DECISION | `DRAFT-ONLY-TASKS.md` |
| S10 | Dashboard consistency | PARTIAL | DEV: 4 / 4 / 4, then 3 / 3 / 3 after "Later", persisted. Declined, resolved, none, pending research and failure states are covered by tests only |
| S11 | Retention | PENDING OWNER DECISION | `RETENTION-INVENTORY.md` |
| S12 | GROWTH-04 preparation | PASS pending review | `GROWTH-04-READINESS.md`; nothing built |
| S13 | QA | PARTIAL | customer journeys on DEV at 1440/768/390/320; **administrator screens not tested** (no administrator sign-in available) |
| S14 | Delivery | PARTIAL | this folder |

## AI evaluation (`evaluation/paired.json`)

13 invented cases, 2 runs each, `deepseek-flash`, draft advice prompt v2. A = no knowledge, B = approved
knowledge, C = approved plus proposed knowledge. Cost about USD 0.031.

| | A | B | C |
|---|---|---|---|
| Automatic checks | 21/26 | 22/26 | 23/26 |
| After reading each failure (author's judgement, not blind) | 22/26 | 23/26 | 25/26 |
| Input / output tokens | 12,220 / 8,502 | 26,832 / 18,668 | 37,960 / 19,866 |

The wording check wrongly flagged "because" and "rather than" sentences. No condition produced a forbidden
claim by this wording check, but the independent review found one it missed (baseline, trend case).

**Blind assessment by the separate reviewer** (26 outputs per condition, condition hidden while judging; the
reviewer had seen one baseline record beforehand): no factual or policy problem in A 21, B 26, C 26; counting
minor issues A 21, B 26, C 24. That favours using knowledge over none, does not separate B from C, and two runs
per case are too few to choose. Knowledge costs two to three times the tokens. The live validator also drops two
good confirmed-service notes, apparently for the word "approve". **OC-06 is not closed and nothing was
activated.** Cases and script: `evaluation/paired_eval.php`.

Review reply cases (positive, Romanian, Spanish, rating only, health details, injection) **did not run**: the
`review_replies` module has used USD 0.54 of its USD 0.50 evaluation limit. The limit was not raised. It does not
stop live reply drafts.

Reduced audit input: `coverage_ledger` and `coverage_exceptions` were removed from `comprehensive_audit` only
because the ledger is already its own prompt variable (checked in code and in the active template). No paired
model run was made.

## Independent review (a separate agent, same session; not owner or external acceptance)

It did not clear the first version. Confirmed and fixed, each with a regression test unless noted:

| Finding | Fix |
|---|---|
| Accents, apostrophes and plurals bypassed the declined-service guard | one folded spelling for comparison |
| Review replies, post approval/scheduling/editing and description drafts never checked declined work | checked (no dedicated test for replies, posts or descriptions) |
| Website size limit downloaded everything before refusing | aborted in curl; checked against a local server |
| robots.txt groups and redirects, including to another company's site | own/`*` group, redirect must stay on the site and be allowed |
| Special-use IPv6 and two IPv4 ranges treated as public | refused |
| Never-reviewed business showed "nothing to suggest"; attention list ignored profile recommendations | fixed (no dedicated test) |

Counting those recommendations adds one header query; the query budget test moved from below 60 to at most 60.

**Still open:** a paraphrase ("whiten your teeth" for a declined "teeth whitening") is not recognised by any
guard; the reviewer did not re-check the fixes.

## DEV browser proof

`customer-results.json`, `later-results.json`, `screens/`; script `scripts/qa-business-twin-033.mjs`.
Rerun on `9658961f`: the attention list now says "4 recommendations need your answer". No console or HTTP errors, no sideways scroll; another workspace 404; admin page 403 for a customer.
One QA item was set to "Later" through the screen and put back to "new" directly in the database afterwards.

## Production and GROWTH-04 blockers

Independent acceptance; the unattended run; live reviews; retention and processor decisions; administrator
screen check; OC-06.

Screenshots are of the DEV demo business. Pages: Home, Growth Opportunities, Businesses & Locations, Reviews,
Services at 1440, 768, 390 and 320 px; Business Twin history and AI runs. The "Later" run was made on `eb4416bf`/`e49253cc`
code and was not repeated after the review fixes (that path is unchanged).

Known display gap, not fixed: AI runs show no prompt version for profile audits, although the record holds the prompt.

## Documents

`RETENTION-INVENTORY.md`, `DRAFT-ONLY-TASKS.md`, `GROWTH-04-READINESS.md`, `evaluation/`, `screens/`.
