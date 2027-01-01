# GROWTH-05.1.1 — Requirement inventory

Canonical source: the original GROWTH-05.1.1 implementation prompt. Every numbered leaf
requirement below must appear in ACCEPTANCE-MATRIX.md with exactly one row.

## 0. Permanent engineering and acceptance rules

| ID | Requirement |
|---|---|
| 0.1.1 | Read AGENTS.md, the shared Greplio skills, the existing development instructions, the delivery checkpoints and the original product implementation plan before changing anything. |
| 0.1.2 | Record permanently in AGENTS.md that every future implementation prompt must assign a unique hierarchical requirement number to every feature, correction and acceptance condition. |
| 0.1.3 | Require every numbered leaf requirement to have an individually identifiable test or verification procedure. |
| 0.1.4 | Require a final acceptance matrix containing every requirement from the original implementation prompt, without omissions, consolidation or silent removal. |
| 0.1.5 | Use the mandatory acceptance matrix columns: Requirement ID, Requirement, Test ID, Expected result, Actual result, Environment, Status, Evidence, Tested revision. |
| 0.1.6 | Allow PASS, FAIL, BLOCKED, NOT RUN and N/A as acceptance statuses. N/A requires documented justification and owner agreement where it removes an originally mandatory requirement. |
| 0.1.7 | Never report PASS for a test that was not executed. |
| 0.1.8 | Distinguish fixture verification from real provider execution. A passing mocked Google write does not prove a successful real Google write. |
| 0.1.9 | Add a lightweight requirement-coverage check, using the existing delivery tooling where possible, to detect missing requirement IDs, duplicate IDs and acceptance rows without evidence. |
| 0.1.10 | Ensure the permanent rules apply equally to Codex and Claude Code. Verify both agents resolve the same instructions. |
| 0.1.11 | Reject the completion claim if any mandatory requirement is FAIL, BLOCKED or NOT RUN. |
| 0.1.12 | Report progress after each implementation stage, including completed requirement IDs, failures, discoveries, execution time, changed files and remaining work. |
| 0.1.13 | Preserve Greplio's approved runtime AI strategy: DeepSeek V4.1 Flash for text intelligence; OpenAI only for actual post image generation when applicable. Do not activate changed prompts or models without explicit owner approval. |
| 0.1.14 | Prefer APIs and deterministic processing over AI. Use AI only when it provides necessary intelligence that cannot reliably be obtained from structured evidence and existing deterministic logic. |
| 0.1.15 | Do not introduce arbitrary development cost limits. Preserve accurate provider and AI cost accounting and prevent accidental duplicate purchases. |

## 1. Investigation before implementation

| ID | Requirement |
|---|---|
| 1.1.1 | Pull and inspect the latest feature/customer-dashboard branch. Reconcile commit ecd33d2f with the current remote branch and the actual DEV revision. |
| 1.1.2 | Read the GROWTH-05.1 evidence report, acceptance matrix, regression tests and related GROWTH-04.4 checkpoints. |
| 1.1.3 | Log into DEV using the existing authorized QA credentials. Never expose credentials in reports or screenshots. |
| 1.1.4 | Inspect Home, Keyword Research, Competitor Intelligence, Google Maps Rankings, Growth Opportunities, Services, Categories, Business Profile and Business Twin. |
| 1.1.5 | Inspect the database and retained provider observations for the connected Romanian dental clinic, location 106. |
| 1.1.6 | Trace each suggested service from its original evidence through keyword interpretation, service identity, owner question, owner decision, Business Twin fact, prepared action and possible Google update. |
| 1.1.7 | Investigate OpportunityCandidates::clusterConfirmations(), serviceHead(), ServiceIdentity, ServiceAliases, SearchInterpretation, SearchQuality, ServiceInventoryService and GrowthActionBridge. |
| 1.1.8 | Identify all places where discovered keywords or competitor observations can incorrectly become confirmed business offerings. |
| 1.1.9 | Inspect the existing Google integration against the current official Google Business Profile and bundle.social documentation. Document supported category, service and description operations, payload requirements, authorization and read-back behavior. |
| 1.1.10 | Produce a concise investigation report identifying root causes, reusable components and the minimum necessary changes. Do not start a parallel research or optimization engine. |

## 2. Correct service identity and keyword classification

| ID | Requirement |
|---|---|
| 2.1.1 | Remove service clustering based solely on generic head words such as tratament, treatment, service, therapy or consultation. |
| 2.1.2 | Cluster search variations only when evidence establishes that they describe the same actual offering. |
| 2.1.3 | Preserve the original search phrases, language, provider provenance and measured demand when creating a service identity. |
| 2.1.4 | Keep commercially distinct treatments, capabilities, procedures and service types separate, even when they share words. |
| 2.1.5 | Treat generic searches such as general dental treatments as broad evidence, not automatically as a specific service requiring owner confirmation. |
| 2.1.6 | Keep geographical modifiers, prices, opening hours, urgency and insurance qualifications separate from the underlying service identity. |
| 2.1.7 | Prevent unsupported capabilities from being classified as offered solely because the business has a related primary category. |
| 2.1.8 | Prevent competitor offerings from becoming owner-confirmed business facts. |
| 2.1.9 | Reconcile existing incorrectly grouped opportunities using retained evidence. Preserve legitimate owner decisions and flag previously ambiguous decisions for clarification rather than silently propagating them. |
| 2.1.10 | Ensure a confirmation or decline applies only to its intended service and demonstrably equivalent aliases. |
| 2.1.11 | Ensure declined services cannot reappear in future recommendations, descriptions, posts or new service suggestions under equivalent wording. |
| 2.2.1 | Test that implant dentar Iași and prețuri implant dentar produce one service identity. |
| 2.2.2 | Test that tratament retragerea gingiilor, tratament pericoronarită and tratament endodontic remain distinct. |
| 2.2.3 | Test that genuinely equivalent laser dentistry wordings can be associated without merging unrelated treatments. |
| 2.2.4 | Test that cabinet stomatologic Iași does not become an owner service question. |
| 2.2.5 | Test that confirming dental implants does not confirm urgent appointments, endodontics or laser dentistry. |
| 2.2.6 | Test equivalent service classification for a US plumber, German restaurant, Spanish hotel and another non-dental business. |

## 3. Simplify and complete the Services workflow

| ID | Requirement |
|---|---|
| 3.1.1 | Maintain one shared service inventory for Services, Business Twin, growth opportunities and downstream content intelligence. |
| 3.1.2 | Keep the three existing customer-facing sections: Currently on Google; Services you offer that are not yet on Google; Suggested services requiring your confirmation. |
| 3.1.3 | Make every suggested service individually confirmable, declinable or deferrable. |
| 3.1.4 | Display a meaningful reason for each suggestion, including Google service catalogue, competitor evidence, website evidence or customer searches. |
| 3.1.5 | Display the correct number of pending service decisions on Services, Home and the notification system. |
| 3.1.6 | Remove redundant empty tables and unnecessary search controls when there are no services to display. |
| 3.1.7 | Allow an owner to add a genuinely offered custom service using the existing service-management workflow. |
| 3.1.8 | Persist each owner decision immediately and maintain consistent state after page reload, navigation and background intelligence refresh. |
| 3.1.9 | Prepare supported Google service-list improvements following owner confirmation, while respecting the existing publication authorization policy. |
| 3.1.10 | Prevent duplicate prepared actions for the same service and intended change. |
| 3.1.11 | Show clear distinctions between confirmed, prepared, awaiting approval, submitted and verified on Google. |

## 4. Correct international category management

| ID | Requirement |
|---|---|
| 4.1.1 | Establish one canonical Google category identity across Business Profile, Categories, Business Twin, keyword research and competitor intelligence. |
| 4.1.2 | Resolve category labels using the actual business country and selected search language, independently of the dashboard interface language. |
| 4.1.3 | Verify that the Romanian clinic's primary category is presented consistently, using the provider's verified Romanian label while retaining its canonical identity. |
| 4.1.4 | Replace unrestricted category-name entry with a searchable selector backed by the genuine Google category catalogue or the existing verified equivalent. |
| 4.1.5 | Validate selected categories against supported provider identifiers before preparing any change. |
| 4.1.6 | Display primary and additional categories without conflating them. |
| 4.1.7 | Show category recommendations supported by comparable-business evidence, distinguishing total comparable businesses, ranking leaders and top-three observations. |
| 4.1.8 | Never recommend adding a category solely because a competitor has it. Establish business relevance and request owner confirmation when needed. |
| 4.1.9 | Keep category decisions separate from service decisions. |
| 4.1.10 | Test localized category selection and canonical identifier persistence for RO/ro, US/en, DE/de and ES/es. |

## 5. Correct Home, notifications and opportunity evidence

| ID | Requirement |
|---|---|
| 5.1.1 | Use the shared source of truth for pending actions and questions on Home, Services, Categories, Business Profile, Business Twin and Growth Opportunities. |
| 5.1.2 | Eliminate duplicate notifications that represent the same required owner decision. |
| 5.1.3 | Distinguish last intelligence check from last successful profile, demand and Maps measurements. |
| 5.1.4 | Correct the stale Maps freshness display. The January 1 successful measurements must not be presented as if the latest measurements were December 31. |
| 5.1.5 | Preserve each keyword's individual measurement timestamp and compatible ranking history. |
| 5.1.6 | Investigate existing opportunities claiming that the business already provides urgent dental appointments, root canal specialist services or endodontic treatment. |
| 5.1.7 | Require traceable offering evidence before using wording such as "work you already show" or recommending publication of that offering. |
| 5.1.8 | When evidence is insufficient, represent the capability as unconfirmed rather than inventing an existing service. |
| 5.1.9 | Link each actionable recommendation to its exact persisted opportunity or owner decision. |
| 5.1.10 | Ensure completing, declining or deferring an action updates all related screens without duplicating notifications. |

## 6. Complete the business description workflow

| ID | Requirement |
|---|---|
| 6.1.1 | Inspect and reuse the existing description editor, AI task, Business Twin context and profile action workflow. |
| 6.1.2 | Generate a description from confirmed business facts and verified profile information only. |
| 6.1.3 | Use the correct business content language rather than assuming English from a provider category label. |
| 6.1.4 | Prevent unconfirmed services, unsupported specialist qualifications, invented experience, excessive promotional claims and keyword stuffing. |
| 6.1.5 | Validate the generated description against current official GBP description requirements. |
| 6.1.6 | Allow the owner to preview and edit the exact description before authorizing a Google update. |
| 6.1.7 | Preserve the original description and the prepared replacement for comparison. |
| 6.1.8 | Execute a real DeepSeek Flash description-generation test on suitable non-sensitive, authorized QA business evidence and inspect the resulting content in the DEV browser. |
| 6.1.9 | Verify that description execution history records the actual task, model, prompt version, outcome and cost. |

## 7. Profile optimization execution and publication readiness

| ID | Requirement |
|---|---|
| 7.1.1 | Reuse the existing Google profile optimization executor, provider adapter, BusinessAction management and read-back mechanisms. |
| 7.1.2 | Verify separate workflows for category, service and description changes using realistic provider fixtures. |
| 7.1.3 | Before preparing a write, retrieve or validate the current connected profile state. |
| 7.1.4 | Preserve existing unrelated categories, services and profile fields when constructing an update. |
| 7.1.5 | Present the exact intended change to the owner. |
| 7.1.6 | Ensure the owner confirmation and publication authorization semantics are explicit and cannot be bypassed by an AI recommendation, background process or unrelated approval. |
| 7.1.7 | Submit authorized changes using the documented provider-compatible payload. |
| 7.1.8 | Verify the result by reading the actual updated provider state. A successful HTTP response alone is not sufficient proof that Google applied the intended change. |
| 7.1.9 | Record submitted, pending, verified, rejected and failed states accurately. |
| 7.1.10 | Test provider failure, partial update, stale profile state, retry, duplicate submission, external profile change and read-back mismatch. |
| 7.1.11 | Confirm that a failed or pending write cannot be displayed as a verified Google improvement. |
| 7.1.12 | Ensure a real Google publication is performed only for a truthful, individually specified change on a business the owner is authorized to manage, with explicit publication authorization. |
| 7.1.13 | If such authorization is unavailable, complete all independent fixture tests and report the live publication requirement as BLOCKED. Do not enable blanket automatic publishing or invent a successful live result. |

## 8. Regression and independent verification

| ID | Requirement |
|---|---|
| 8.1.1 | Run the full PHPUnit suite on the final implementation revision. |
| 8.1.2 | Run Pint and all applicable existing quality gates. |
| 8.1.3 | Execute individually identifiable regression tests for every numbered functional requirement in this prompt. |
| 8.1.4 | Verify tenant and location isolation for recommendations, decisions, prepared changes and publication operations. |
| 8.1.5 | Deploy the exact tested implementation revision to DEV and verify the actual served application and worker revision. |
| 8.1.6 | Run authenticated Playwright verification at 1440, 768, 390 and 320 px on all affected customer screens. |
| 8.1.7 | Test the relevant buttons, dialogs, confirmations, navigation links, persistence and error states. Loading a page alone is insufficient. |
| 8.1.8 | Independently inspect the actual rendered screenshots for layout, empty states, readability, navigation and mobile usability. |
| 8.1.9 | Verify no unintended horizontal scrolling, console errors, page errors or failed application requests. |
| 8.1.10 | Verify the relevant administrative screens, including AI history, provider operations and profile-action execution history. |
| 8.1.11 | Require independent execution-based QA to assess the original numbered requirements, reproduce the key defects and review the final corrections. |
| 8.1.12 | Repeat affected tests after every correction resulting from independent review. |

## 9. Final evidence and delivery

| ID | Requirement |
|---|---|
| 9.1.1 | Save the original numbered requirements as REQUIREMENTS.md in the package evidence directory. |
| 9.1.2 | Deliver ACCEPTANCE-MATRIX.md and a machine-readable equivalent containing exactly one row for every numbered leaf requirement. |
| 9.1.3 | Deliver the investigation report, before-and-after screenshots, execution traces, test results and provider-operation evidence. |
| 9.1.4 | Produce a standalone HTML report, PDF report, downloadable evidence ZIP and SHA-256 checksum. |
| 9.1.5 | Verify that the downloaded ZIP contains the latest evidence and matches its published checksum. |
| 9.1.6 | Record the implementation commit, deployed revision, evidence commit, branch and independent reviewer result. |
| 9.1.7 | Summarize actual AI and provider costs by operation, distinguishing paid operations from free recovery and retained-evidence reuse. |
| 9.1.8 | Update RELEASE-CHECKPOINTS.md and the shared development handoff so either Codex or Claude Code can resume without reconstructing the conversation. |
| 9.1.9 | Report total requirements, PASS, FAIL, BLOCKED, NOT RUN and N/A counts. Confirm that these totals reconcile exactly with the requirements inventory. |
| 9.1.10 | Do not declare GROWTH-05.1.1 complete until every mandatory requirement is individually accepted. |

## 10. Scope and next milestone

| ID | Requirement |
|---|---|
| 10.1.1 | Do not rebuild Business Twin, keyword research, Maps rankings, competitor collection or AI Brain. |
| 10.1.2 | Do not clear existing useful business data, owner decisions, provider observations or ranking history as a shortcut to correcting classification. |
| 10.1.3 | Keep the customer experience simple, mobile-first and consistent with the existing Greplio dashboard. |
| 10.1.4 | Once this package is accepted, prepare the next milestone, GROWTH-05.2, covering the remaining evidence-backed Google profile improvements. |
