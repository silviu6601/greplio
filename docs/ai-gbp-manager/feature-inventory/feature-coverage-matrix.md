# Greplio feature coverage matrix

Generated 2026-12-20 from `feature-registry.json` (tested revision `2f36495`).
The denominator is frozen: owner-approved mandatory customer-value and operational features. Billing (GB-01) is excluded as explicitly deferred by owner decision.

## Coverage summary

| Axis | Count | Percent of frozen denominator |
| --- | ---: | ---: |
| Total approved mandatory requirements | 41 | — |
| Fully implemented | 31 | 75.6% |
| Implemented but unverified (live/external) | 2 | 4.9% |
| Partially implemented | 7 | 17.1% |
| Missing | 1 | 2.4% |
| Browser-verified (local, full) | 23 | 56.1% |
| Browser-verified (partial) | 7 | 17.1% |
| Real-data-verified | 12 | 29.3% |
| Fixture-only data verification | 17 | 41.5% |
| Externally blocked / unverified live | 3 | 7.3% |
| Independently accepted | 0 | 0.0% |
| Independent acceptance pending | 37 | 90.2% |

These percentages are deliberately separate. There is no combined score; a feature can be implemented locally while still being browser-unverified, real-data-unverified or externally blocked.

## Feature status table

| ID | Feature | Scope | Implementation | Browser | Real data | Independent | Blockers |
| --- | --- | --- | --- | --- | --- | --- | --- |
| G1-01 | Logged-out owner searches and selects the exact business branch and service area. | customer | implemented | verified_local | verified | pending | Headless autocomplete could not be captured locally in a prior run; full logged-out selection through registration remains an open R1 gate. |
| G1-02 | Business understanding and focused owner questions. | customer | implemented | verified_local | verified | pending | Ask-later uses one fixed follow-up interval. |
| G1-03 | Relevant commercial keyword discovery and local demand. | customer | implemented | verified_local | verified | pending | Radiant near-duplicate HVAC keyword variants flagged in backlog; one complete unseen-business end-to-end run still pending budget. |
| G1-04 | Geographic visibility heatmap on a 10x10 grid. | customer | implemented | verified_local | verified | pending | Canonical 10x10 scope correction accepted at artifact level; no dedicated customer ranking-comparison page yet. |
| G1-05 | Complete local competitor comparison. | customer | implemented | verified_local | verified | pending | Standalone competitor score 81/100 below the 90/100 gate; advanced identity edge cases remain in backlog. |
| G1-06 | Comprehensive Google profile findings. | customer | implemented | verified_local | verified | pending | None critical for the audit path. |
| G1-07 | Review reputation and activity explanation. | customer | implemented | verified_local | verified | pending | Competitor reputation enrichment not implemented. |
| G1-08 | Google post and photo activity check. | customer | implemented | verified_local | verified | pending | None critical for the audit path. |
| G1-09 | Professional personalized prepared improvements. | customer | implemented | verified_local | verified | pending | GrowthActionBridge covers service-list improvements only; other safe fields remain in the older flow. |
| G1-10 | Prioritized 30-day growth plan from one shared engine. | customer | implemented | verified_local | verified | pending | No-action and eligibility selection fixed in R1a; formal acceptance open. |
| G1-11 | Revenue break-even calculator. | customer | implemented | verified_local | not_applicable | pending | None critical. |
| G1-12 | Honest AI-search visibility status. | customer | implemented | verified_local | not_applicable | pending | None. |
| G1-13 | Shareable report HTML, PDF and conversion CTA. | customer | implemented | verified_local | verified | pending | CTA capture duplicates opening in one prior run; fresh selection through registration still open. |
| G2-01 | Anonymous audit is claimed into the connected account after registration. | customer | implemented | verified_local | fixture_only | pending | Standalone report conversion does not auto-preselect the audited listing (P2). |
| G2-02 | Authorized Google Business Profile connection. | customer | implemented_unverified | not_applicable | externally_blocked | pending | Live Google OAuth unavailable in development; no retained verified NeoQRcode place_id. |
| G2-03 | Exact business identity matching between audit and managed profile. | customer | partial | partial | fixture_only | pending | Live identity match unverified without OAuth. |
| G2-04 | Owner service decisions are remembered and stop repeated asks. | customer | implemented | verified_local | fixture_only | pending | Ask-later uses fixed interval. |
| G2-05 | Exact prepared service diff with approval. | customer | implemented | verified_local | fixture_only | pending | No in-app 'I did this in Google' reporting button yet. |
| G2-06 | Secure manual handoff when publishing is unavailable. | customer | implemented | verified_local | fixture_only | pending | Dedicated owner-reported completion state deferred. |
| G2-07 | Location-level manager/viewer access. | customer | implemented | verified_local | not_applicable | pending | None critical. |
| G3-01 | Safe simulated execution of profile changes. | customer | implemented | verified_local | fixture_only | pending | None critical. |
| G3-02 | Real Google profile mutation with read-back verification. | customer | implemented_unverified | not_applicable | externally_blocked | pending | No authorized live mutation destination; external Google writes disabled. |
| G3-03 | Comparable baseline and follow-up measurements. | customer | implemented | partial | verified | pending | No dedicated customer ranking-comparison page; repeat scans are snapshots, not growth. |
| G4-01 | Content topics chosen from learned business facts. | customer | implemented | verified_local | fixture_only | pending | External publishing disabled and unverified. |
| G4-02 | AI-drafted posts and website articles (draft only). | customer | implemented | partial | fixture_only | pending | Content calendar not scheduled automatically; publishing disabled. |
| G4-03 | Photo requests with secure scoped upload. | customer | implemented | partial | fixture_only | pending | Full browser journey not yet exercised in this inventory pass. |
| G4-04 | Authorized review import and synchronization. | customer | partial | partial | externally_blocked | pending | Automatic provider sync off by default; no connected location. |
| G4-05 | Human-reviewed AI review reply drafts. | customer | implemented | partial | fixture_only | pending | Submission disabled without authorized destination. |
| G4-06 | Sensitive review safeguard. | customer | implemented | partial | fixture_only | pending | None critical. |
| G4-07 | Neutral review growth materials and QR tracking. | customer | implemented | verified_local | not_applicable | pending | Print PNG clipping previously flagged; R5.1 wrap fix visually unverified. |
| G4-08 | Profile Guard material-change detection. | customer | implemented | verified_local | fixture_only | pending | Provider refresh disabled by default. |
| G4-09 | Weekly owner summary. | customer | partial | verified_local | fixture_only | pending | Manually triggered only in local; scheduled dispatch added but no provider operations. |
| G5-01 | Recurring daily/weekly/monthly/quarterly due orchestration. | customer | partial | none | fixture_only | pending | Only weekly queued job exists; daily/monthly/quarterly orchestration missing. |
| G5-02 | Monthly growth focus selection with fresh discovery. | customer | partial | none | fixture_only | pending | No new monthly discovery/refresh in current implementation; detected state not excluded. |
| G5-03 | Period-correct monthly performance report contract. | customer | partial | none | fixture_only | pending | No customer-facing page or PDF yet. |
| G5-04 | Owner-facing monthly report HTML/PDF and Mailpit digest. | customer | missing | none | none | pending | R5.1 partial; owner-facing monthly report and digest not implemented. |
| G5-05 | Explicit managed-location entitlement. | customer | partial | none | fixture_only | pending | Still selects first N connected IDs rather than explicit purchased assignments. |
| GA-01 | Admin AI Brain for per-feature models, prompts, evaluation and rollback. | admin | implemented | none | not_applicable | not_applicable | None critical. |
| GA-02 | Admin business managers overview. | admin | implemented | none | not_applicable | not_applicable | None critical. |
| GA-03 | Prospect desk and prospect intelligence settings. | admin | implemented | none | not_applicable | not_applicable | None critical. |
| GA-04 | Admin profile audit and guard dashboards. | admin | implemented | none | not_applicable | not_applicable | None critical. |
| GB-01 | Stripe test checkout, entitlement allocation and webhook lifecycle. | billing-deferred | missing | none | externally_blocked | pending | Explicitly deferred by owner decision; billing outside current product-value scope. |

## Non-passing mandatory IDs

| ID | Reason not fully passing |
| --- | --- |
| G1-01 | independent acceptance pending |
| G1-02 | independent acceptance pending |
| G1-03 | independent acceptance pending |
| G1-04 | independent acceptance pending |
| G1-05 | independent acceptance pending |
| G1-06 | independent acceptance pending |
| G1-07 | independent acceptance pending |
| G1-08 | independent acceptance pending |
| G1-09 | independent acceptance pending |
| G1-10 | independent acceptance pending |
| G1-11 | independent acceptance pending |
| G1-12 | independent acceptance pending |
| G1-13 | independent acceptance pending |
| G2-01 | fixture-only data, independent acceptance pending |
| G2-02 | implemented but live-unverified, externally blocked, independent acceptance pending |
| G2-03 | partial implementation, partial browser verification, fixture-only data, independent acceptance pending |
| G2-04 | fixture-only data, independent acceptance pending |
| G2-05 | fixture-only data, independent acceptance pending |
| G2-06 | fixture-only data, independent acceptance pending |
| G2-07 | independent acceptance pending |
| G3-01 | fixture-only data, independent acceptance pending |
| G3-02 | implemented but live-unverified, externally blocked, independent acceptance pending |
| G3-03 | partial browser verification, independent acceptance pending |
| G4-01 | fixture-only data, independent acceptance pending |
| G4-02 | partial browser verification, fixture-only data, independent acceptance pending |
| G4-03 | partial browser verification, fixture-only data, independent acceptance pending |
| G4-04 | partial implementation, partial browser verification, externally blocked, independent acceptance pending |
| G4-05 | partial browser verification, fixture-only data, independent acceptance pending |
| G4-06 | partial browser verification, fixture-only data, independent acceptance pending |
| G4-07 | independent acceptance pending |
| G4-08 | fixture-only data, independent acceptance pending |
| G4-09 | partial implementation, fixture-only data, independent acceptance pending |
| G5-01 | partial implementation, no browser verification, fixture-only data, independent acceptance pending |
| G5-02 | partial implementation, no browser verification, fixture-only data, independent acceptance pending |
| G5-03 | partial implementation, no browser verification, fixture-only data, independent acceptance pending |
| G5-04 | missing, no browser verification, independent acceptance pending |
| G5-05 | partial implementation, no browser verification, fixture-only data, independent acceptance pending |
| GA-01 | no browser verification |
| GA-02 | no browser verification |
| GA-03 | no browser verification |
| GA-04 | no browser verification |

