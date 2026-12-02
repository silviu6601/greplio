# Phase 4 — Business AI Manager Foundation

Date: 2026-12-02. Phase 4 is read-only for external Google content.

## Architecture

```text
Google connection
      |
      v
RunBusinessAssessmentJob (unique, bounded retries, queue: ai)
      |
      v
BusinessContextService -> versioned BusinessFact provenance
      |
      v
BusinessAssessmentService -> BudgetGuard -> AiProviderRouter
      |
      +-> versioned BusinessGrowthPlan
      +-> registered BusinessAction proposals
      +-> one deduplicated BusinessRequest per information need
```

The shared Central AI Brain `business_manager` intelligence owns research,
versioned knowledge and the assessment, planning, evaluation and request
prompts. Each location stores only its own manager state.

## Durable business context

`business_facts` stores versioned values with source, observation,
verification/confirmation date, freshness and verification status. The source
classes are verified provider, customer-confirmed, public observation, AI
hypothesis and unknown. AI hypotheses cannot replace verified provider facts.

The current bundle.social integration supplies verified connected Google
business identity, name and address. Category, hours, website, services,
description, reviews and media inventory remain explicitly unknown because the
provider contract does not supply them.

## Planning and action safety

Each assessment creates one immutable plan version, retires the prior active
plan and can validly conclude that no action is necessary. Actions must exist in
`BusinessActionRegistry`; evidence keys must reference stored facts. Phase 4
registry operations are information requests or internal review only.

## Customer requests

Requests are deduplicated, expiring, location-scoped and recipient-scoped.
Recipients receive signed links; GET is read-only and completion uses POST plus
CSRF. Submitted field names are filtered against the durable request allowlist,
so a recipient cannot overwrite identity facts or add unrequested context. One
recipient completion resolves the request and cancels remaining recipient
deliveries. A promise to provide a photograph does not satisfy the separate
photo-upload completion criterion. No actual email/SMS reminder campaign is
introduced.

## Scheduling and costs

- initial assessment after successful Google connection;
- due assessments dispatched every 15 minutes through Horizon;
- unique job keys, bounded retries/backoff and two-hour stale-job recovery;
- paused/disconnected locations stop automated work;
- atomic cost reservations precede every paid operation;
- settled, failed and expired paid reservations count toward global daily and
  monthly AI ceilings;
- DeepSeek peak published rates: `$0.30` input / `$1.20` output per 1M tokens;
- assessment cap: `$0.25`;
- provider-confirmed invoice cost remains separate from estimated usage cost.

Observed assessment cost averaged `$0.002145` over three calls, approximately
`$0.009296` per location per 30-day month at the weekly cadence. This is an
estimated token-price calculation, not a provider-confirmed invoice. Future
content execution is additional.

## Admin

Admin → Business AI Managers shows connected business, manager/assessment
status, last/next run, fact provenance counts, active plan, proposed actions,
pending request, errors, prompt/knowledge versions, token usage and estimated
cost. Retry and pause/resume are server-authorized.
