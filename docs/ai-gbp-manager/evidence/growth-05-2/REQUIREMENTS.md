# GROWTH-05.2 — Requirement inventory

Canonical source: the GROWTH-05.2 implementation prompt. Every numbered leaf
requirement below must appear in ACCEPTANCE-MATRIX.md with exactly one row.

## 0. Permanent rules

| ID | Requirement |
|---|---|
| 0.1.1 | Read AGENTS.md, shared skills, RELEASE-CHECKPOINTS.md, DELIVERY-PROOF.md and the GROWTH-05.1.3 evidence. |
| 0.1.2 | Preserve compatibility with Claude Code and Codex. |
| 0.1.3 | Preserve the owner-approved DeepSeek Flash runtime AI policy. Do not change active prompts, models or providers without explicit owner approval. |
| 0.1.4 | Use deterministic processing and provider APIs wherever possible. Do not introduce arbitrary spending limits or additional approval gates for already-authorized development and DEV provider expenses. |
| 0.1.5 | Every numbered requirement must appear individually in the acceptance matrix with its own executed verification evidence. |
| 0.1.6 | Report progress after each stage, including elapsed time, implementation changes, tests, costs and remaining requirements. |

## 1. Investigate and reconcile existing intelligence

| ID | Requirement |
|---|---|
| 1.1.1 | Inspect the current Git branch, deployed revision, existing database and GROWTH-05.1.3 evidence. |
| 1.1.2 | Sign in to https://dev.greplio.com using the authorized QA account. Reproduce the independently observed discrepancies below. |
| 1.1.3 | Investigate why location 106 has six decisions on Services but seven on Home. |
| 1.1.4 | Investigate why Growth Opportunities still displays separate Endodontic Treatment, Tratamentul Endodontic and Root Canal Specialist questions despite the new classification rules. |
| 1.1.5 | Investigate why Growth Opportunities still reports December 31 as the latest successful Maps measurement while two ranking grids display January 1. |
| 1.1.6 | Reuse the existing intelligence cycle or reconciliation mechanism to reprocess retained evidence under the current classification rules. Do not purchase new provider results or delete existing history merely to resolve stale derived records. |
| 1.1.7 | Preserve confirmed and declined decisions, existing proposals, provider purchases, measured rankings and audit history. Retire obsolete unconfirmed opportunities through the existing lifecycle. |
| 1.1.8 | Verify idempotency: running reconciliation twice must not create new duplicate opportunities, service decisions or questions. |
| 1.1.9 | Verify consistent service decisions, counts, opportunities and successful measurement dates across Home, Services, Business Twin, Growth Opportunities and rankings. |

## 2. Research the existing provider integration

| ID | Requirement |
|---|---|
| 2.1.1 | Inspect the existing BundleSocialClient, ProfileProposalService, ProfileChangeExecutionService, GrowthActionBridge and associated models and queues. |
| 2.1.2 | Verify the current official provider documentation for location reads, location updates, available categories and service-list updates. |
| 2.1.3 | Document which operations are already implemented, which are partially implemented and which require corrections. Reuse existing code before introducing anything new. |
| 2.1.4 | Verify the exact mapping from Greplio tenant and location to bundle.social team and authorized Google listing. |

## 3. One simple improvement workflow

| ID | Requirement |
|---|---|
| 3.1.1 | Confirming a business fact must not be confused with approving an external publication. |
| 3.1.2 | When a confirmed fact reveals a supported profile improvement, Greplio must prepare the proposed change automatically without requiring the owner to re-enter the information. |
| 3.1.3 | Present the current Google value, exact proposed value, source of the recommendation and the approval action. |
| 3.1.4 | A proposal must remain a draft until the owner explicitly approves its exact contents. |
| 3.1.5 | Before execution, read the current authorized provider state and compare it with the state used to construct the proposal. |
| 3.1.6 | If the relevant provider state has changed, prevent an obsolete proposal from overwriting the newer information. Prepare an updated preview where appropriate. |

## 4. Category optimization

| ID | Requirement |
|---|---|
| 4.1.1 | Preserve canonical Google category IDs and localized catalogue labels. |
| 4.1.2 | Verify primary-category and additional-category changes independently, including search, selection, removal, preview, approval and cancellation. |
| 4.1.3 | Preserve unrelated category information when changing one category. Do not accidentally replace the complete category collection. |
| 4.1.4 | Revalidate selected IDs against the correct market catalogue. Reject unsupported, invalid and duplicate identifiers. |
| 4.1.5 | Never add categories solely because competitors use them or because associated keywords have high volume. |
| 4.1.6 | Test that changing catalogue labels or business market language does not alter canonical category identities. |

## 5. Service optimization

| ID | Requirement |
|---|---|
| 5.1.1 | Use the existing canonical service inventory as the source for confirmed, declined and unconfirmed services. |
| 5.1.2 | Check service-list editing eligibility using the provider's actual capabilities. |
| 5.1.3 | Support verified predefined service identities and valid owner-confirmed custom services. |
| 5.1.4 | Read and preserve the complete existing provider service list when preparing an addition. |
| 5.1.5 | Preserve supported service descriptions, pricing, existing structured IDs and other fields that are not being changed. |
| 5.1.6 | Prevent duplicate services through aliases and confirmed canonical identities. Do not infer semantic equivalence solely from similar spelling. |
| 5.1.7 | Ensure unrelated services remain separate. Use dental, plumbing, restaurant and hotel fixtures to verify that the implementation generalizes. |
| 5.1.8 | Verify that a declined service cannot reappear through verified equivalent aliases. |
| 5.1.9 | Verify the complete service workflow from owner confirmation through proposal, approval, execution and read-back. |

## 6. Business description optimization

| ID | Requirement |
|---|---|
| 6.1.1 | Reuse Business Twin facts and the existing AI Brain description task. |
| 6.1.2 | Produce a description in the business's resolved content language, using confirmed business facts and appropriate relevant wording. |
| 6.1.3 | Enforce the Google description length limit of 750 characters and applicable content policies. |
| 6.1.4 | Exclude invented services, credentials, awards, experience, prices, guarantees and unsupported promotional claims. |
| 6.1.5 | Keep the actual current description separate from the AI-generated draft until publication is verified. |
| 6.1.6 | Record the description generation's actual task, provider, model, prompt version, input evidence, execution outcome and cost in AI History. |
| 6.1.7 | Test generation, manual editing, cancellation, approval, execution and read-back. |

## 7. Reliable execution and read-back

| ID | Requirement |
|---|---|
| 7.1.1 | Reuse the existing execution service and state machine. Distinguish draft, approved, submitted, waiting for verification, verified and failed outcomes using clear existing or minimally extended states. |
| 7.1.2 | Enforce tenant and location authorization on every execution and read-back operation. |
| 7.1.3 | Prevent duplicate submissions from repeated clicks, job retries and concurrent workers. |
| 7.1.4 | Test provider success, rejection, timeout, lost response, disconnected account, unsupported capability and stale state. |
| 7.1.5 | After a timeout or unknown submission outcome, check provider state before attempting another write. |
| 7.1.6 | Verify the requested change using a subsequent authorized provider read. Do not mark the improvement verified solely because PATCH returned success. |
| 7.1.7 | Distinguish provider-confirmed changes from public listing visibility when Google still has an outstanding review or propagation process. |
| 7.1.8 | Refresh the relevant Business Twin facts from verified provider observations. Complete the corresponding opportunity only when the intended outcome is supported by evidence. |
| 7.1.9 | Preserve auditable before/after values, execution attempts, timestamps, provider outcomes and costs. |
| 7.1.10 | Prepare one real, truthful change for an authorized test location. Display its exact contents and request explicit authorization for that particular external write. |

## 8. Customer experience

| ID | Requirement |
|---|---|
| 8.1.1 | Retain the current simple navigation and mobile-first interface. |
| 8.1.2 | Ensure Categories, Services and Business Profile each present the current information, prepared improvements and relevant owner decisions without duplicate forms. |
| 8.1.3 | Home must accurately show what Greplio prepared, what needs approval, what was executed and what was verified. |
| 8.1.4 | Notifications must resolve after the corresponding decision is made and must not reappear after reload or recurring research. |
| 8.1.5 | Verify the actual dashboard interaction flows at 1440, 768, 390 and 320 px. |

## 9. Finish the acceptance evidence corrections

| ID | Requirement |
|---|---|
| 9.1.1 | Preserve the historical 121-row and 73-row matrices. Append a reconciliation showing which previous PASS requirements were contradicted by later observations. |
| 9.1.2 | Fix the demonstrated validator defect: an artifact containing a failed test from an older revision must not validate a current PASS. |
| 9.1.3 | An evidence file containing only a requirement ID must not validate as an execution result. |
| 9.1.4 | Record tested revisions in the actual PHPUnit, Playwright and Node execution metadata. Do not derive the execution revision solely from a generator environment variable. |
| 9.1.5 | Validate exact test identities, actual recorded outcomes and revision consistency. Support multiple executed checks for requirements that cover multiple interactions or screens. |
| 9.1.6 | Correct the misleading mappings: opening the category editor is not proof of searching, selecting, removing and previewing a category change. |
| 9.1.7 | Record page-load checks separately from interaction checks. Nine page loads must never be reported as nine completed interactive scenarios. |
| 9.1.8 | Reuse the existing validator and test artifacts. Do not introduce a second acceptance framework. |

## 10. Verification and delivery

| ID | Requirement |
|---|---|
| 10.1.1 | Run the full PHPUnit suite, Pint and acceptance-validator tests on the final implementation revision. |
| 10.1.2 | Run authenticated DEV browser verification against the actual deployed application. |
| 10.1.3 | Execute and visually inspect desktop and mobile workflows, including exact change previews and provider result states. |
| 10.1.4 | Use an independent reviewer to execute critical scenarios. Fix confirmed defects and rerun affected tests. |
| 10.1.5 | Verify authorized admin AI Tasks, AI History and Provider Operations screens. Report missing access as BLOCKED rather than passing unexecuted tests. |
| 10.1.6 | Produce the acceptance matrix with one row per numbered requirement. |
| 10.1.7 | Publish the HTML report, PDF, evidence ZIP, verified SHA-256 checksum, screenshots, execution artifacts and cost ledger. |
| 10.1.8 | Commit, push, verify the deployed revision and update RELEASE-CHECKPOINTS.md. |
| 10.1.9 | Distinguish implementation completion from independent acceptance and live publication proof. |
| 10.1.10 | Recommend the smallest remaining work required before GROWTH-06 automatic Google post generation. |
