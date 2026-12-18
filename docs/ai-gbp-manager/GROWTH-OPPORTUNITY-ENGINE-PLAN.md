# Growth Opportunity Engine — Implementation Plan

Strategic goal: turn reliable business, keyword, demand, visibility and
competitor evidence into prioritized, evidence-backed growth opportunities,
then execute authorized improvements and measure outcomes.

## Already implemented

- Business identity verification and public profile evidence.
- Service inventory and candidate-offering evidence.
- Website evidence and deterministic audit rules.
- Keyword discovery, intent taxonomy and search-demand research.
- Google Ads keyword/search-volume adapters.
- Google Maps coordinate visibility scans.
- Competitor discovery, identity, ownership and commercial relevance.
- Centralized Admin AI Brain, prompt versioning and cost tracking.

## Partially implemented

- Keyword-to-service mapping exists for verified offerings but the full
  discovery-and-clustering workflow is not integrated.
- Owner confirmation supports Yes/No/Unsure in parts of the workflow, but
  business memory and repeated-question prevention need consolidation.
- Ranking and competitor measurements exist, but are not yet combined into
  one prioritized opportunity engine.

## Proposed packages

### 04A — Keyword discovery and local demand

Understand the business, generate relevant keyword seeds, discover additional
search terms through the appropriate DataForSEO keyword endpoints, and
research supported geographic search demand. Preserve language, geographic
scope, monthly trend availability, honest low-volume handling, duplicate
suppression and provider cost tracking.

### 04B — Keyword intent and service mapping

Classify commercial intent, cluster variations, connect keywords to existing
services, identify potential new services and separate unknown from confirmed
services. Prevent duplicate opportunities and exclude irrelevant demand.

### 04C — Growth opportunity engine

Combine local demand, business knowledge, service and category evidence,
ranking visibility, competitor evidence, website evidence and business
preferences into prioritized opportunities. Each opportunity explains what
was discovered, why it matters, supporting evidence, confidence, the
recommended improvement, required owner involvement and how results will be
measured.

### 04D — Owner confirmation and business memory

Ask only necessary questions, support Yes/No/Unsure, remember responses,
avoid repeated questions, update business knowledge, support corrections and
prepare recommendations for approval. Keep service confirmation separate from
publication consent.

### 05 — Action engine

Service, category, description and attribute optimization, keyword-driven
Google Business Profile posts and website content recommendations, with
appropriate approval and execution workflows and post-change verification.

### 06 — Results and continuous optimization

Recurring comparable ranking measurements, competitor and demand change
detection, authorized Google Business Profile performance, customer
interaction and qualified-inquiry measurement, monthly progress reports and
continuous reprioritization.

## Recommendation

Implement **04C — Growth Opportunity Engine** as the next substantial
package, preceded only by the minimum 04A/04B integration required for
demand-and-service evidence to feed it. Do not split this into many small
patches. Reuse the centralized AI Brain, existing evidence model and report
engine.
