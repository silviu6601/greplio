# DataForSEO — live catalogue validation and research corrections
Date: 2026-12-08. Companion to DATAFORSEO-COMPETITIVE-INTELLIGENCE.md. Documentation only; do not interrupt Section 02A.

## Authenticated zero-cost API findings
All catalogue calls returned status 20000 and cost 0.
- GET /v3/keywords_data/google_ads/locations/RO and /v3/serp/google/locations/RO: 1210 entries each. Iași city code 1011828, exact name Iasi,Iasi County,Romania, parent 20903. Romania 2642. The previous resolver failure is not evidence of missing Romanian catalogue support. Test actual Maps and Ads tasks before claiming live functionality. Maintain endpoint-specific catalogues; normalize diacritics and use code rather than guessed city strings.
- GET /v3/ai_optimization/gemini/llm_scraper/locations/RO: same Iași city entry.
- GET /v3/ai_optimization/chat_gpt/llm_scraper/locations/RO: Romania 2642 only.
- GET /v3/dataforseo_labs/locations_and_languages: Romania/ro, 26,375,461 keywords and 1,460,806 SERPs; no city-level Labs catalogue entry observed. Use Labs country-level discovery and Google Ads city-level measurement where supported. Counts are dataset size, not demand.
- GET /v3/ai_optimization/llm_mentions/locations_and_languages: Romania/ro, google platform, 1,025,150 responses. ChatGPT indexed mentions are US English only per docs. Do not conflate with fresh LLM Responses or scraper coverage.
- API version reported 0.1.20261117. Catalogue access is verified; paid searches and account-specific usage limits are not verified.

## Corrections to supplied research
- Maps depth 100 is within base billing unit, but may return fewer than 100. Label not found in returned results; only say outside top 100 if 100 relevant ranked results actually observed. Disable search_places for local-intent pilot if appropriate; calculate_rectangles doubles cost. Compare coordinate and city-code behavior, keep zoom fixed.
- Competitor medians are descriptive benchmarks, not ranking rules or causation. Separate policy/accuracy checks from peer comparisons and evidence coverage.
- Public omission does not prove a connected field empty. Resolve identity first; do not invent gaps for the demo listing if no matching public profile.
- LLM Responses supports ChatGPT, Claude, Gemini and Perplexity, but location and web search parameters differ. Responses are model API samples, not consumer UI. Record model, query, locale, actual sources, retrieval status and date. Verify per-platform geography before production.
- LLM cost includes tokens AND extra features such as web search; record result.money_spent and task cost without double-counting. See https://dataforseo.com/help-center/how-the-price-for-using-llm-responses-endpoints-is-calculated
- Standard Maps $0.0006, priority $0.0012, live $0.002 per base SERP. Regular Google Reviews standard $0.00075/10, priority $0.0015/10. Extended Reviews is a different product with identifier surcharge. See https://dataforseo.com/pricing/business-data/google-reviews-api and https://dataforseo.com/pricing/google-serp/google-maps-serp-api.
- Attached PDF budget rows sum to about $0.2105 free and $0.788 paid per four-week month, before model tokens, web search fees, keyword discovery task fees, retries, other services. Priority Maps adds $0.0882, live adds $0.2058 vs standard. A calendar month averages ~4.33 weeks; do not use four-week estimate as exact annualized cost. A full audit latency is the critical path across all endpoints, not Maps alone.
- DataForSEO legal FAQ prohibits untransformed standalone redistribution absent agreement. Confirm customer-facing derived reports, evidence retention, exported raw payloads, review content and maps licensing before launch. https://dataforseo.com/help-center/quick-answers-to-frequently-asked-legal-questions
- The supplied Paige PDF previously showed 7x7 heatmaps; do not claim Paige has no grids without verifying current same-business evidence.

## Next pilot (requires approved spend)
Stage 1: verified real Iași storefront, US storefront and US service-area business; separately test connected demo identity. One public profile per business, three candidate commercial terms, 3x3 grid per term, depth 100. 81 Maps tasks total, base live cost $0.162. Verify result identity, actual depth, location sensitivity and check_url, keyword coverage and actual latency. Then expand to 7x7 only after evidence passes. For AI pilot use fixed natural local non-brand queries and compare API vs supported scraper. Record every cost and response status; no fake results.
Stage 2: integrate existing adapters and evidence model, no new framework. Preserve native SaaSykit, report-local vertical UI, HTML/PDF parity, short top summary, calculator immediately before last AI Manager section, honest Coming soon labels. Add per-feature intelligence to existing Admin AI Brain. Use existing ten-business benchmark plus Romanian case. Full evidence ZIP on DEV and independent acceptance for implementation milestones.
Public profile enrichment first; relevant keyword shortlist before final geographic scan; aggregate competitors from same scan, selectively enrich, then profile optimization, review and content intelligence, AI visibility. Do not implement all features simultaneously.

## Remaining blockers
No paid requests executed in this research. No actual public listing match or live ranking/keyword/review/AI results verified. GitHub code search returned no matches and indexes default branch only; inspect current feature branch adapters locally in Codex before asserting coverage. No application changes.
