# BUSINESS-TWIN-03.3: owner decisions and final closure (30 December 2026)

Status: delivered for owner and independent acceptance. **Not self-accepted.** One timed item is still open (S6).
This report replaces the status table of the earlier package.

## Requirements

| # | Requirement | Status | Evidence and limit |
|---|---|---|---|
| 1 | Administrator access and screens | PASS pending review | Signed-in DEV browser: AI tasks, providers, AI Brain modules, history, Business Managers. A 500 on one module page was found and fixed; admins can now download original provider answers |
| 2 | Live reviews | BLOCKED (external) | The only connected business has 0 reviews. Nothing was fabricated or published |
| 3 | Eligible AI processor | PASS pending review | Private-data tasks run on OpenAI and are refused elsewhere; other work stays on DeepSeek. Owner to confirm OpenAI data sharing is off |
| 4 | Retention | PARTIAL | Disconnect removes connected reviews; approved cleanup removed 32 invented reviews. Open: listing name/address after disconnect, reviewer names in public data, DeepSeek and bundle.social written terms |
| 5 | Evaluation limits | DONE | $0.50 research limit removed for three modules; cost still recorded |
| 6 | Knowledge and prompts | PARTIAL | OC-06 run and blind-scored. Weekly advice activated (owner approval). Some tasks still have no active prompt |
| 7 | Declined services | PARTIAL | Synonyms and translations matched; loose paraphrases still pass |
| 8 | Independent QA | PASS for the four blockers | Reviewer refused the first version, then cleared the fixes; residuals below |
| 9 | Unattended collection | PENDING | Due 31 December 2026 05:22 Europe/Bucharest; not triggered |
| 10 | GROWTH-04 preparation | PASS pending review | `../GROWTH-04-READINESS.md`; nothing built |
| 11 | Delivery | This package | |

## Checks

- Full tests: 1,504 passed (8,833 assertions). Pint passed. Surface gate: 112 page loads, 0 problems.
- DEV, signed in, "Later" on one item: Home, Growth Opportunities and Businesses & Locations went from 4 to 3 and
  stayed after reload. Run on `ed0eb347`; the later commit only widens one wording check in the admin assessment.
  The item was restored. Other workspace 404, customer on admin 403. No console or server errors.
- A first run of this check mistook Home for Businesses & Locations; it was repeated through the real sidebar link.
- Weekly advice is active but appears to customers only after a search research cycle, which the demo business has
  not run. Not seen on a customer screen.

## Evaluation (`oc06.json`, 15 invented cases, 2 runs; blind scoring by the reviewer)

| Advice arm | ok | minor | problem | cost USD |
|---|---|---|---|---|
| gpt-6-luna, approved knowledge | 25 | 5 | 0 | 0.011 |
| gpt-6.1-terra, approved knowledge | 24 | 6 | 0 | 0.067 |
| gpt-6-luna, no knowledge | 22 | 6 | 2 | 0.007 |
| gpt-6-luna, candidate knowledge | 23 | 5 | 2 | 0.013 |

The reviewer scored one candidate item as a problem on a wrong assumption; corrected above. Candidate knowledge
was not activated. Replies: luna 9 ok / 3 minor, terra 10 / 2, no problems.

## Left open

Progression: the 05:22 unattended run, and owner or independent acceptance.
Production launch: processor agreements, OpenAI data-sharing setting, retention decisions above, credit monitoring
(OpenAI ran out of credit for part of 30 December; private tasks failed and did not fall back).
External: a connected business with real reviews.
Later improvements: paraphrase matching ("We paint houses" for Painting), the negation guard in the admin
assessment check, one-word verb aliases.
Accepted as low sensitivity unless the owner says otherwise: declined-service names and typed service entries go
to DeepSeek.
