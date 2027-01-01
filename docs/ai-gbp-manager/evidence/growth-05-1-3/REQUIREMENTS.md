# GROWTH-05.1.3 — Requirement inventory

Canonical source: the GROWTH-05.1.3 implementation prompt. Every numbered leaf
requirement below must appear in ACCEPTANCE-MATRIX.md with exactly one row.

## 0. Permanent engineering rules

| ID | Requirement |
|---|---|
| 0.1.1 | Read AGENTS.md, the shared project skills, DELIVERY-PROOF.md, RELEASE-CHECKPOINTS.md and the preceding acceptance matrices. |
| 0.1.2 | Maintain compatibility with both Claude Code and Codex. |
| 0.1.3 | Greplio runtime text AI remains DeepSeek Flash under the existing owner-controlled configuration. Do not change providers, models or active prompts without explicit owner approval. |
| 0.1.4 | Prefer deterministic code, existing structured provider data and existing APIs over additional AI calls. |
| 0.1.5 | Do not hardcode location 106, dental terminology, Romania or the examples below into production behavior. |
| 0.1.6 | Every numbered leaf requirement in this prompt must have exactly one corresponding acceptance-matrix row. |
| 0.1.7 | Report progress after each implementation and verification stage, including elapsed time, findings, changed files, test results and outstanding requirement IDs. |

## 1. Investigation before implementation

| ID | Requirement |
|---|---|
| 1.1.1 | Inspect the current local, GitHub and deployed DEV revisions. Establish the exact tested code revision. |
| 1.1.2 | Sign in to https://dev.greplio.com using the existing authorized QA credentials. Never expose credentials in evidence. |
| 1.1.3 | Inspect location 106 across Home, Services, Categories, Business Profile, Keyword Research, Competitor Intelligence, Growth Opportunities, Google Maps Rankings and Business Twin. |
| 1.1.4 | Reproduce the defects described below using the current database, provider evidence and authenticated UI. |
| 1.1.5 | Document the actual root cause, existing implementation to reuse and proposed minimal correction before editing. |

## 2. Category localization

| ID | Requirement |
|---|---|
| 2.1.1 | Investigate why the Categories table displays “Clinică de stomatologie” while the existing category inside its editor displays “Dental clinic”. |
| 2.1.2 | Reuse the canonical category resolver and provider catalogue. Ensure existing selections and search-result selections use consistent localized labels. |
| 2.1.3 | Keep the underlying Google category identifier unchanged. Never replace a canonical category identifier with a translated label. |
| 2.1.4 | Test the complete primary-category workflow: open, search, select, remove, preview and cancel. |
| 2.1.5 | Test the equivalent additional-category workflow, including multiple selections, duplicate prevention and cancellation. |
| 2.1.6 | Verify that cancellation leaves the original category and prepared-change state unchanged. |
| 2.1.7 | Test invalid identifiers, unavailable catalogues and unsupported market/language combinations. Do not silently substitute US/English. |

## 3. Canonical service identities

| ID | Requirement |
|---|---|
| 3.1.1 | Trace the seven current service suggestions through discovery, catalogue mapping, ServiceInventoryService, aliases, owner decisions and Growth Opportunities. |
| 3.1.2 | Resolve equivalent service concepts across languages and sources through the existing canonical identity mechanism. |
| 3.1.3 | Preserve original search phrases and provenance as supporting evidence. Deduplicating decisions must not delete valuable keyword observations or the underlying search measurements. |
| 3.1.4 | Distinguish an actual service from practitioner titles, categories, qualifications, informational searches and ambiguous wording. Investigate “Root Canal Specialist”. Do not automatically turn it into a confirmed endodontic service or incorrectly assert that the clinic offers specialist treatment. |
| 3.1.5 | Never merge distinct treatments merely because they share general words such as treatment, service, repair or installation. |
| 3.1.6 | A declined canonical service must not reappear through verified translations, aliases, catalogue suggestions or retained keyword observations. |
| 3.1.7 | Reconcile existing candidates without deleting confirmed owner decisions. Preserve conflicting historical decisions for explicit resolution rather than silently choosing one. |
| 3.1.8 | Add multinational regression scenarios covering dental services, plumbing, restaurants and hotels. |

## 4. Maps measurement freshness

| ID | Requirement |
|---|---|
| 4.1.1 | Investigate the discrepancy between the January 1 measurements in Google Maps Rankings and the December 31 measurement summary in Growth Opportunities. |
| 4.1.2 | Establish the authoritative timestamp for each successful measurement and its associated market, language, scan settings and provider evidence. |
| 4.1.3 | Distinguish the latest successful measurement, oldest active measurement, latest attempted refresh and next scheduled refresh. |
| 4.1.4 | Use consistent date semantics across Home, Growth Opportunities, Keyword Research and Google Maps Rankings. |
| 4.1.5 | Failed or pending measurements must never advance successful-measurement freshness. |
| 4.1.6 | Verify all three existing ranking grids without repurchasing them unnecessarily or fabricating fresh results. |

## 5. Simplify owner attention

| ID | Requirement |
|---|---|
| 5.1.1 | Trace the current 26 notifications to actual persisted questions, recommendations, service decisions and category decisions. |
| 5.1.2 | Identify overlapping decisions rather than merely changing displayed counts. |
| 5.1.3 | Reuse one underlying owner decision wherever multiple screens discuss the same business fact. |
| 5.1.4 | Ensure Home, notifications, Services, Categories, Business Twin and Growth Opportunities use consistent attention semantics. |
| 5.1.5 | Test pending, confirmed, declined, deferred and prepared-change states, including persistence after reload and intelligence refresh. |

## 6. Verified Google profile change workflow

| ID | Requirement |
|---|---|
| 6.1.1 | Inspect current bundle.social documentation and the existing implementation for category, service and description updates. |
| 6.1.2 | Verify the complete preparation workflow: business fact → owner decision → proposed change → exact preview → explicit approval → execution → provider read-back. |
| 6.1.3 | Verify that accepting a business fact is distinct from approving its publication. |
| 6.1.4 | Execute positive and negative provider-fixture tests covering successful writes, rejected writes, timeouts, duplicate submission and read-back mismatches. |
| 6.1.5 | Verify that the application never marks a profile improvement as published and verified solely because a request was submitted successfully. |
| 6.1.6 | A real Google profile change requires explicit authorization for the particular location and exact change. Do not enable unrestricted public writing to satisfy the acceptance matrix. |

## 7. Correct the acceptance evidence system

| ID | Requirement |
|---|---|
| 7.1.1 | Preserve the original 121 requirement IDs and their historical acceptance results. |
| 7.1.2 | Produce a separate GROWTH-05.1.3 requirements register and acceptance matrix. |
| 7.1.3 | Remove hardcoded PASS outcomes from the generator. A manually maintained mapping between requirement IDs and test IDs is acceptable; manually preassigning successful outcomes is not. |
| 7.1.4 | Derive automated test outcomes from actual PHPUnit, Playwright and Node test-result artifacts. |
| 7.1.5 | Manual verification records must identify the executed steps, expected result, observed result, reviewer, timestamp, tested revision and evidence artifact. |
| 7.1.6 | Verify that each referenced evidence artifact exists and contains the corresponding execution record. A valid-looking filename is insufficient. |
| 7.1.7 | Require the tested revision. Reject missing revisions, mismatched revisions, failed tests, skipped tests and stale evidence used to assert current behavior. |
| 7.1.8 | Use the central validator directly in the matrix-generation workflow. Validation failure must prevent publication of an accepted matrix. |
| 7.1.9 | Add negative tests proving that invented files, invented test IDs, empty execution artifacts, incorrect revisions and fabricated PASS records are rejected. |
| 7.1.10 | Reconcile the original acceptance matrix with new findings. A previously marked PASS contradicted by current execution evidence must not remain PASS. |

## 8. Independent execution and visual verification

| ID | Requirement |
|---|---|
| 8.1.1 | Run the full PHPUnit suite on the final code revision. |
| 8.1.2 | Run Pint, acceptance-validator tests and relevant frontend checks. |
| 8.1.3 | Deploy the final tested revision to DEV and verify the actual served application revision. |
| 8.1.4 | Run authenticated Playwright tests at 1440, 768, 390 and 320 px on the nine affected customer screens. |
| 8.1.5 | Test real UI interactions, not only page navigation and screenshot capture. |
| 8.1.6 | Inspect the resulting screenshots visually for clipping, layout, readability, redundant controls, incorrect language and misleading status labels. |
| 8.1.7 | Use an independent reviewer to execute the critical scenarios and inspect the evidence, rather than merely reading the implementation report. |
| 8.1.8 | Fix independently confirmed defects and rerun affected tests against the corrected revision. |
| 8.1.9 | Verify authorized admin surfaces covering AI Tasks, AI History and Provider Operations. If an authorized account is unavailable, mark these checks BLOCKED. |

## 9. Mandatory delivery

| ID | Requirement |
|---|---|
| 9.1.1 | Produce one acceptance matrix containing every leaf requirement in this prompt. |
| 9.1.2 | Provide the complete investigation, root-cause findings, implementation changes, test results, visual evidence, costs and independent review. |
| 9.1.3 | Publish a standalone HTML report, PDF, evidence ZIP and SHA-256 checksum. Verify the downloadable archive. |
| 9.1.4 | Commit and push the implementation and evidence. Record implementation, tested, deployed and evidence revisions separately. |
| 9.1.5 | Update RELEASE-CHECKPOINTS.md so either Claude Code or Codex can resume. |
| 9.1.6 | Do not declare the package complete while mandatory requirements remain failed, blocked or unexecuted. |

## 10. Scope and next milestone

| ID | Requirement |
|---|---|
| 10.1.1 | Do not clear existing business data or purchase new research simply to make the dashboard look correct. |
| 10.1.2 | Do not introduce additional AI providers, overlapping engines or unnecessary database abstractions. |
| 10.1.3 | Focus on a simple owner experience: Greplio investigates, prepares improvements, asks only essential questions and verifies the outcome. |
| 10.1.4 | End with a recommendation for GROWTH-05.2, focused on closing the authorized Google profile execution loop before moving into automatic content generation. |
