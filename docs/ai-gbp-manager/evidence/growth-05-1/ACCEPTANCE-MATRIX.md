# GROWTH-05.1 — requirement and acceptance matrix

DEV status on `feature/customer-dashboard`. Statuses are implementation/test/live
verification only. Independent acceptance and independent visual acceptance are
separate owner/reviewer decisions.

| # | Acceptance requirement | Status | Evidence |
| --- | --- | --- | --- |
| 1 | Equivalent keyword aliases produce one owner question | Verified live | Growth Opportunities shows one treatment question |
| 2 | Distinct services remain distinct | Verified tests | imaging stays separate from treatment |
| 3 | Confirmed service generates a proposal | Implemented + fixture | ServiceInventoryTest, GrowthActionBridgeTest |
| 4 | Declined service never generates an inappropriate proposal | Implemented + fixture | ServiceInventoryTest |
| 5 | Repeated confirmations do not duplicate records | Implemented | decision update-or-create |
| 6 | Current Google services are preserved | Implemented | payload builder merges into existing list |
| 7 | Unsupported categories/service capabilities handled | Implemented | eligibility guards |
| 8 | Category questions synchronize between screens | Verified live | Categories + Growth Opportunities |
| 9 | Localized labels retain canonical identities | Implemented | canonical resolver retained |
| 10 | Existing descriptions and unrelated fields remain intact | Implemented | field-scoped payloads |
| 11 | Owner approval is specific to the proposed change | Implemented | fingerprint-hashed approval |
| 12 | Stale proposals cannot overwrite external changes | Implemented | stale-proposal invalidation |
| 13 | Provider timeout recovery does not duplicate writes | Implemented | execution lock + reconciliation |
| 14 | Verified changes appear in Work Completed | Implemented | applied_verified status |
| 15 | Cross-tenant access prevented | Implemented | LocationAccessService |
| 16 | Full suite and Pint | Verified | 1603 tests, 9282 assertions, 0 failures |
| 17 | Signed-in DEV browser 1440/768/390/320 | Verified live | 24 captures, 0 errors/overflow |
| 18 | Independent acceptance | Not awarded here | reviewer decision |
| 19 | Independent visual acceptance | Pending | ChatGPT vision review |
