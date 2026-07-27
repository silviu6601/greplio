# Greplio Risk Alert AI Triage Baseline

## Purpose

Risk Alerts help the business owner prioritize reviews that may need manager attention, service recovery, compliance review, or pattern investigation.

## AI Config

Risk triage uses only its own config:
- GREPLIO_RISK_TRIAGE_AI_ENABLED
- GREPLIO_OPENAI_RISK_TRIAGE_MODEL
- GREPLIO_OPENAI_RISK_TRIAGE_REASONING_EFFORT
- GREPLIO_OPENAI_RISK_TRIAGE_MAX_OUTPUT_TOKENS

### Accepted Runtime
- model: gpt-5.6-terra
- reasoning effort: low
- max output tokens: blank/null

## Safety
- Risk Alerts do not auto-report reviews.
- Risk Alerts do not publish replies.
- Risk Alerts do not call Google reporting endpoints.
- Risk Alerts do not send external alerts unless explicitly configured elsewhere.
- Mark resolved and Dismiss are local status updates only.

## List Page
Shows one row per review, ranked by risk. Visible owner-facing fields: Location, Review with rating and real review text, Triage summary, Priority, Risk type, Why it matters, Manager action, Status, Urgency.

## Detail Page
Accepted card order: 1. Customer Review, 2. Suggested Public Reply, 3. Manager Brief, 4. Recommended Action Plan, 5. Status / Audit, 6. Quick Actions.

### Suggested Public Reply Rules
- Existing public reply = already-published owner reply.
- Suggested Public Reply = real Greplio suggested reply from Reviews and A.I. Replies.
- Risk triage reply guidance is not shown as Suggested Public Reply.
- If no real suggested reply exists, show clear empty state and link.
- Copy suggested reply appears only when real suggested reply exists.

### Quick Actions
Open original review, Reviews and A.I. Replies, Copy suggested reply (only when available), Copy action plan, Mark resolved, Dismiss.

## Content Quality
- Manager summary, why it matters, and action plan should use concrete facts from the review.
- Avoid generic text like: Customer left a critical review mentioning, This issue risks significant brand damage, This complaint could escalate, Investigate with manager as full owner action.
