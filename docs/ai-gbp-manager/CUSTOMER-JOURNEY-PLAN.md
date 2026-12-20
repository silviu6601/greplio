# Greplio customer journey plan

Proposed journey-first sequencing for owner review. Reuses existing R1–R5 work; does not reopen billing, self-accept any release, authorize external publication/outreach, or require rebuilding already working features. Read FEATURE-DELIVERY-CONTROL.md and RELEASE-CHECKPOINTS.md.

## Product promise

Show the local business owner what can be improved, explain why with genuine evidence, and offer to manage the recurring work. Target $99/month/location; no rankings, revenue or bookings guarantees. Main market US local businesses, initially plumbing and HVAC. 

## Three entry paths, shared identity and intelligence

A. Sales-assisted prospect report. From an internal authorized prospect tool, search Google Maps for an exact listing (city/category/business name), verify branch/place identity and website, run a public-data audit, inspect report before sharing. Produce stable public-safe report link, standalone HTML/PDF and sanitized JSON. Copy a personalized truthful outreach draft for human review; no automatic sending in implementation/QA. Only claim analysis actually performed. A public report link confers no account or management access.
B. Self-service public audit. Visitor selects exact listing, runs same public audit without OAuth, sees progress, result, evidence and clear CTA to register/connect the same business. Partial results/retry and wrong-listing correction. 
C. Direct connection. Owner registers/login, explicitly authorizes Google connection, selects exact managed location, reads available authorized state and generates baseline connected audit. If OAuth unavailable, demonstrate local isolated QA using real public listing identity/snapshot with simulated connection explicitly labelled; no false owner confirmation or write capability.

Two audit scopes (public and connected), one business intelligence pipeline and one opportunity schema. Connected observations enrich/reconcile public findings, not blindly replace facts or reset history. Match exact location under verified tenant authorization; stale public report cannot authorize a location claim. Multiple branches, reconnect, conflicting IDs, denied authorization, duplicate audit, data gaps and no-op must be tested. Keep prior snapshot and original report, build new version only when evidence changes.

## First report: sell insight, not report length

First screen: exact business, observed date/scope, concise what is strong, 1–3 highest-value evidence-backed opportunities and immediate next step. Owner can inspect details (business profile completeness, website/confirmed services, local commercial demand and distinct search intents, ranking of prioritized keywords using canonical 10x10 grid per measured keyword, comparable relevant competitors, recent review/reputation insights, profile/content/photo observations where available). Each primary opportunity shows fact, business relevance, proposed work, owner question if needed, uncertainty, source date and success measure. Do not treat unknown or absent provider fields as proof a business lacks something. Never use speculative lost revenue, fabricated scarcity or guaranteed results. Public audit cannot show connected-only analytics or private info; distinguish public/authorized facts and unavailable data. Expose appropriate public share link and optional PDF; evidence in HTML and JSON; avoid sending a huge attachment by default. Include honest healthy/no-action case. Clear CTA carries report identity safely into authorized onboarding. No new billing work.

## Journey-first implementation sequence

J1 Audit acquisition and usefulness: audit both public entry modes (assisted search and self-service) and direct-connected baseline path using existing engine; inspect actual app and improve only missing or misleading behavior. Run end-to-end for real plumbing, HVAC and contrasting healthy/sparse business; include at least one unseen business. Fresh genuine provider measurements where needed, reuse known-good artifacts for regression. Verify report consistency, share safety, CTA route, failed/partial state. Inventory real controls and screenshots; not a broad audit rebuild. 
J2 Claim/connect and first decision: retain exact identity, evidence and prior report; reconcile authorized current profile; owner confirms an uncertain service only once; plan suppresses declined/resolved opportunities; show clear first task. 
J3 First useful work: prepare exact profile diff and relevant AI content, approve/reject, revalidate, authorized execution/manual handoff or explicitly simulated result and measurable baseline. No live mutation without separate exact authorization.
J4 Ongoing manager: review/reputation, content, photo collection, profile guard, keyword/competitor/ranking discovery and recurring jobs shown as prioritized action queue, not disconnected screens. 
J5 Results and renewal value: real weekly summary and monthly report with dated comparable observations, work provenance, next focus, digest and actual costs; no invented customer outcomes. Billing unchanged. 
J6 Real owner pilot after applicable acceptance and authorization gates.

## Proof per journey

Each feature must have a reachable UI or appropriate observable internal result; evidence from real app, not fabricated HTML. Actual browser navigation, safe interactions, state/reload, screenshots 1440/390 and responsive bounds 320/768, application-generated HTML/PDF where appropriate, sanitized JSON, logs and real data provenance. Track stable feature IDs and independent acceptance, not claimed completion. Test one normal and contrasting/negative case; map to existing feature registry. Use existing tools; no new infrastructure package. Authorized isolated QA and $100/day shared testing ceiling plus narrower configured guards. Keep real public data, public-to-connected reconciliation, simulated connection/write and genuine authorized integration clearly distinct. Capture screenshots even without vision. Publish evidence to GitHub. No automated prospect messages, live Google writes, publication, customer communications or charges during development. Product owner to approve final customer pitch and pilot.
