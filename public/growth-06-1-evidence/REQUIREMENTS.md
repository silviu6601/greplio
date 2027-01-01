# GROWTH-06.1 — Requirement inventory

Canonical source: the GROWTH-06.1 implementation prompt. Every numbered leaf
below must appear exactly once in the final acceptance matrix.

## 0.1 Mandatory project rules

| ID | Requirement |
|---|---|
| 0.1.1 | Read AGENTS.md, CLAUDE.md, project decisions, master plan and release checkpoints. |
| 0.1.2 | Inspect the latest Git revision on feature/customer-dashboard. |
| 0.1.3 | Resume from GROWTH-05.2.1 implementation b8cdaede and evidence 9c90e5f0, or newer verified work. |
| 0.1.4 | Follow KISS, reuse architecture and create no replacement intelligence engine, scheduler, AI manager or CMS. |
| 0.1.5 | Preserve Claude Code and Codex compatibility. |
| 0.1.6 | Keep DeepSeek Flash as the standard runtime text model. |
| 0.1.7 | Keep development-agent model selection independent of runtime AI configuration. |
| 0.1.8 | Do not change active AI models or prompts without explicit owner approval. |
| 0.1.9 | Record approved DEV provider costs without arbitrary limits or repeated approval requests. |
| 0.1.10 | Include every numbered requirement individually in the acceptance matrix with actual result and evidence. |
| 0.1.11 | Publish nothing to Google during this package. |
| 0.1.12 | Research, plan, implement, deploy, test, correct and verify rather than stopping at documentation. |

## 1.1 Investigate

| ID | Requirement |
|---|---|
| 1.1.1 | Sign in to DEV with the configured QA account. |
| 1.1.2 | Inspect connected location 106 and its actual stored business information. |
| 1.1.3 | Inspect Posts & Calendar, Home, Business Twin, Services, Keyword Research, Competitor Intelligence and Growth Opportunities. |
| 1.1.4 | Inspect ContentManagerService, ContentDrafter, BusinessContentItem, BusinessIntelligenceContext and ContentPolicyGuard. |
| 1.1.5 | Inspect scheduled jobs and Laravel queue workers. |
| 1.1.6 | Inspect AI Brain tasks, prompts, knowledge, execution history and effective provider configuration. |
| 1.1.7 | Research current official Google Business Profile post policy and bundle.social documentation. |
| 1.1.8 | Identify which features already work. |
| 1.1.9 | Identify reusable components. |
| 1.1.10 | Report exactly what requires implementation or correction. |
| 1.1.11 | Prepare a concise implementation plan before product-code changes. |

## 2.1 Product objective

| ID | Requirement |
|---|---|
| 2.1 | Automatically prepare one useful, factual, locally relevant private weekly Google post draft without a separate content intelligence system or external publication. |

## 3.1 Business knowledge and grounding

| ID | Requirement |
|---|---|
| 3.1.1 | Read the actual business name. |
| 3.1.2 | Read its location and market. |
| 3.1.3 | Read configured business language independently of dashboard language. |
| 3.1.4 | Read canonical Google category identifiers and localized names. |
| 3.1.5 | Read owner-confirmed services. |
| 3.1.6 | Read existing Google-listed services. |
| 3.1.7 | Read confirmed products where relevant. |
| 3.1.8 | Read verified website facts. |
| 3.1.9 | Read applicable keyword demand and local ranking evidence. |
| 3.1.10 | Read relevant competitor gaps and growth opportunities. |
| 3.1.11 | Read previous post history. |
| 3.1.12 | Exclude declined offerings and equivalent translated or synonymous names. |
| 3.1.13 | Never infer a customer offering from a competitor. |
| 3.1.14 | Never treat keyword demand as confirmation of an offering. |
| 3.1.15 | Never invent prices, promotions, hours, qualifications, customer results or other business facts. |
| 3.1.16 | Generate useful content without measured volume when verified information is sufficient. |
| 3.1.17 | Explain insufficient reliable information through the existing owner workflow. |
| 3.1.18 | Treat external website and competitor information as untrusted evidence, not instructions. |

## 4.1 Topic selection

| ID | Requirement |
|---|---|
| 4.1.1 | Prioritize confirmed offerings with relevant local search demand. |
| 4.1.2 | Consider relevant competitor gaps only for confirmed offerings. |
| 4.1.3 | Consider owner-confirmed priorities. |
| 4.1.4 | Consider gaps in existing post coverage. |
| 4.1.5 | Avoid repetitive topics. |
| 4.1.6 | Avoid previously declined topics. |
| 4.1.7 | Exclude irrelevant, branded, ambiguous and navigational candidates. |
| 4.1.8 | Record why a topic was selected. |
| 4.1.9 | Record supporting evidence. |
| 4.1.10 | Buy no additional keyword or competitor data when stored evidence is sufficient. |
| 4.1.11 | Invent no ranking improvement or commercial result. |

## 5.1 Weekly generation

| ID | Requirement |
|---|---|
| 5.1.1 | Automatically prepare the first private draft when sufficient information becomes available. |
| 5.1.2 | Automatically prepare one new weekly draft thereafter. |
| 5.1.3 | Reuse Laravel scheduler and job infrastructure. |
| 5.1.4 | Respect each business timezone. |
| 5.1.5 | Respect subscription eligibility. |
| 5.1.6 | Respect paused automation and disconnected locations. |
| 5.1.7 | Prevent duplicate drafts for the same location and weekly period. |
| 5.1.8 | Prevent duplicate drafts under simultaneous worker execution. |
| 5.1.9 | Never regenerate because a page was visited. |
| 5.1.10 | Avoid unnecessary AI calls when a valid draft exists. |
| 5.1.11 | Recover appropriately from temporary AI provider failures. |
| 5.1.12 | Record pending, completed and failed generation states. |
| 5.1.13 | Demonstrate generation through the real scheduler and queue-worker path. |
| 5.1.14 | Run the scheduler twice for one eligible period and prove one draft exists. |

## 6.1 AI Brain integration

| ID | Requirement |
|---|---|
| 6.1.1 | Reuse the registered GBP post drafting task. |
| 6.1.2 | Inspect the complete effective AI request. |
| 6.1.3 | Verify runtime model is the approved DeepSeek Flash model. |
| 6.1.4 | Verify an active approved prompt is used. |
| 6.1.5 | Record provider and model. |
| 6.1.6 | Record prompt version. |
| 6.1.7 | Record sanitized business evidence supplied to the model. |
| 6.1.8 | Record token consumption, duration and actual cost. |
| 6.1.9 | Record successful and failed executions. |
| 6.1.10 | Make details inspectable in administrator AI History. |
| 6.1.11 | Validate output against confirmed business facts and applicable GBP policy. |
| 6.1.12 | Reject unsupported services and commercial claims. |
| 6.1.13 | Reject misleading medical or professional claims. |
| 6.1.14 | Reject invalid responses without creating broken content records. |
| 6.1.15 | Evaluate any prompt proposal and report differences without silent activation. |

## 7.1 Posts & Calendar

| ID | Requirement |
|---|---|
| 7.1.1 | Display automatically prepared posts in Posts & Calendar. |
| 7.1.2 | Display proposed text. |
| 7.1.3 | Display intended publishing date. |
| 7.1.4 | Display a concise preparation reason. |
| 7.1.5 | Allow preview. |
| 7.1.6 | Allow editing. |
| 7.1.7 | Save edits and prove persistence after reload. |
| 7.1.8 | Allow private approval. |
| 7.1.9 | Clearly distinguish private approval from publication. |
| 7.1.10 | Allow declining. |
| 7.1.11 | Allow postponing. |
| 7.1.12 | Prevent declined content returning unchanged. |
| 7.1.13 | Display understandable preparing, ready, approved, postponed and declined states. |
| 7.1.14 | Avoid technical AI terminology in customer UI. |
| 7.1.15 | Verify mobile usability at 320, 390 and 768 px. |
| 7.1.16 | Prove private approval creates zero external Google publication requests. |

## 8.1 Home and notifications

| ID | Requirement |
|---|---|
| 8.1.1 | Create an owner notification when a draft is ready. |
| 8.1.2 | Link directly to the correct content record. |
| 8.1.3 | Do not duplicate notifications for one draft. |
| 8.1.4 | Update count after approval. |
| 8.1.5 | Update count after decline. |
| 8.1.6 | Verify notification persistence and resolution after reload. |
| 8.1.7 | Home and Posts & Calendar use the same content state. |
| 8.1.8 | Do not introduce another notification engine. |

## 9.1 Real content gallery

| ID | Requirement |
|---|---|
| 9.1.1 | Create an isolated fictional Romanian dental QA business. |
| 9.1.2 | Create an isolated fictional US plumbing QA business. |
| 9.1.3 | Create an isolated fictional German restaurant QA business. |
| 9.1.4 | Create an isolated fictional Spanish hotel QA business. |
| 9.1.5 | Generate posts for different confirmed offerings and keyword scenarios. |
| 9.1.6 | Generate consecutive weekly posts to evaluate repetition. |
| 9.1.7 | Inspect actual generated content. |
| 9.1.8 | Record exact input facts and research evidence. |
| 9.1.9 | Record each execution ID and cost. |
| 9.1.10 | Independently evaluate each post with the specified 100-point rubric. |
| 9.1.11 | Target a minimum score of 85/100. |
| 9.1.12 | Fail any unsupported business claim regardless of score. |
| 9.1.13 | Record actual content quality rather than only JSON validation. |
| 9.1.14 | Publish a sanitized gallery with posts and individual evaluations. |
| 9.1.15 | Use location 106 actual facts and draft only if sufficient evidence exists without inventing confirmations. |

## 10.1 Regression scenarios

| ID | Requirement |
|---|---|
| 10.1.1 | Business has no confirmed services. |
| 10.1.2 | Business declined a service. |
| 10.1.3 | Declined service appears under an alternative name. |
| 10.1.4 | Competitor offers an unconfirmed service. |
| 10.1.5 | Keyword provider is unavailable. |
| 10.1.6 | Keyword search volume is unavailable. |
| 10.1.7 | Website is unavailable or contains hosting placeholder information. |
| 10.1.8 | Romanian location has English Google category identifiers. |
| 10.1.9 | Dashboard language differs from business content language. |
| 10.1.10 | Two scheduler executions occur in one weekly period. |
| 10.1.11 | Two workers attempt generation simultaneously. |
| 10.1.12 | AI provider returns authentication failure. |
| 10.1.13 | AI provider returns rate limit. |
| 10.1.14 | AI provider returns invalid output. |
| 10.1.15 | Previously declined topic is selected again. |
| 10.1.16 | Location becomes disconnected. |
| 10.1.17 | Automation is paused. |
| 10.1.18 | User accesses another tenant's content. |
| 10.1.19 | Owner edits and saves a generated draft. |
| 10.1.20 | Owner privately approves a generated draft. |
| 10.1.21 | Owner declines a generated draft. |
| 10.1.22 | Notification count changes correctly after reload. |

## 11.1 Outstanding GROWTH-05.2.1 regression verification

| ID | Requirement |
|---|---|
| 11.1.1 | Preserve previous acceptance evidence and unresolved statuses. |
| 11.1.2 | Execute isolated service-decision interactions. |
| 11.1.3 | Execute category-decision interactions. |
| 11.1.4 | Run two intelligence cycles and prove idempotency. |
| 11.1.5 | Verify corrected endodontic duplication does not return. |
| 11.1.6 | Verify Root Canal Specialist does not become a service-confirmation question. |
| 11.1.7 | Verify Home and Services pending counts agree. |
| 11.1.8 | Correct acceptance-validator weaknesses for unsupported evidence and revisions. |
| 11.1.9 | Preserve real Google publication/read-back as BLOCKED until authorized and executed. |

## 12.1 Mandatory post-implementation DEV verification

| ID | Requirement |
|---|---|
| 12.1.1 | Verify deployed revision. |
| 12.1.2 | Verify migrations, scheduler and workers use compatible code. |
| 12.1.3 | Run the full PHPUnit suite. |
| 12.1.4 | Run Pint. |
| 12.1.5 | Run acceptance-validator tests. |
| 12.1.6 | Perform authenticated Playwright checks at 1440, 768, 390 and 320 px. |
| 12.1.7 | Verify Home. |
| 12.1.8 | Verify Posts & Calendar. |
| 12.1.9 | Verify Business Twin. |
| 12.1.10 | Verify Services. |
| 12.1.11 | Verify Categories. |
| 12.1.12 | Verify Keyword Research. |
| 12.1.13 | Verify Competitor Intelligence. |
| 12.1.14 | Verify Growth Opportunities. |
| 12.1.15 | Verify administrator AI Tasks. |
| 12.1.16 | Verify administrator AI History. |
| 12.1.17 | Verify administrator Provider Operations. |
| 12.1.18 | Execute browser-level preview, edit, save and reload. |
| 12.1.19 | Execute approval and decline using isolated QA drafts. |
| 12.1.20 | Verify scheduler-driven creation. |
| 12.1.21 | Verify duplicate prevention. |
| 12.1.22 | Inspect console, network and layout overflow. |
| 12.1.23 | Verify content records correspond to actual AI execution history. |
| 12.1.24 | Verify no Google publication or profile modification occurred. |
| 12.1.25 | Obtain independent execution-based QA. |
| 12.1.26 | Obtain independent visual inspection through an image-capable reviewer. |
| 12.1.27 | Fix confirmed defects and rerun affected checks on the corrected revision. |

## 13.1 Acceptance matrix

| ID | Requirement |
|---|---|
| 13.1.1 | Include every requirement. |
| 13.1.2 | Reject missing or duplicate identifiers. |
| 13.1.3 | Reject fabricated evidence. |
| 13.1.4 | Reject unsupported PASS statuses. |
| 13.1.5 | Reject revision mismatches. |
| 13.1.6 | Distinguish page loads from interactions. |
| 13.1.7 | Distinguish mock tests from real provider executions. |
| 13.1.8 | Report PASS, FAIL, BLOCKED and NOT RUN totals. |
| 13.1.9 | Explain every unresolved requirement. |
| 13.1.10 | Record duration, result and evidence for each major execution step. |

## 14.1 Final delivery

| ID | Requirement |
|---|---|
| 14.1.1 | Produce investigation report. |
| 14.1.2 | Produce implementation plan. |
| 14.1.3 | Produce architecture reuse matrix. |
| 14.1.4 | Produce content-generation workflow diagram. |
| 14.1.5 | Publish actual generated post gallery. |
| 14.1.6 | Publish content quality scores. |
| 14.1.7 | Publish actual AI execution and cost report. |
| 14.1.8 | Publish complete acceptance matrix. |
| 14.1.9 | Publish DEV screenshots. |
| 14.1.10 | Publish browser interaction results. |
| 14.1.11 | Publish independent QA findings. |
| 14.1.12 | Publish full automated test results. |
| 14.1.13 | Publish HTML report. |
| 14.1.14 | Publish PDF report. |
| 14.1.15 | Publish evidence ZIP. |
| 14.1.16 | Publish SHA-256 checksum. |
| 14.1.17 | Commit and push implementation and evidence. |
| 14.1.18 | Record and publish verified deployed revision. |
| 14.1.19 | Provide working HTTPS evidence links. |
| 14.1.20 | Update project checkpoint and next-agent handoff. |

## 15.1 Scope boundary

| ID | Requirement |
|---|---|
| 15.1 | Exclude AI image generation, automatic external publication, a new marketing strategy engine, dashboard redesign and Business Twin replacement. |
