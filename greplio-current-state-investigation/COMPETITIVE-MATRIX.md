# Greplio vs Paige — competitive feature matrix

This is a distilled, evidence-based copy of
`docs/ai-gbp-manager/COMPETITIVE-MATRIX.md`. Status reflects actual DEV
behaviour, not class existence. Visual acceptance pending independent ChatGPT
review.

| Paige capability | Greplio status | Notes |
| --- | --- | --- |
| Business discovery and selection | Verified | Google Places autocomplete -> candidate confirm -> generate |
| Automatic business understanding | Verified | normalized public observation + profile audit |
| Intelligent keyword discovery | Partial | adaptive prompt registered, production runs fall back (empty response) |
| Recommended keywords, optional editing | Missing | shown but not customer-editable |
| Geographic area, optional adjustment | Partial | bounded 3-keyword x 9-point scan; radius not customer-adjustable |
| Progressive AJAX processing | Verified | Livewire stage list queued/running/completed |
| Customer-facing Growth Audit | Verified | two-column premium report |
| Performance measurements | Verified | Local Visibility %, rank, top-3/top-10 |
| Profile evaluation cards | Verified | RAG component bars |
| Competitor intelligence | Verified | nearby comparator + rating/review charts |
| Market/search opportunities | Partial | search demand + sampled positions |
| Geographic visibility | Verified | heatmap from real coordinates |
| AI visibility | Missing | Google-first scope, intentionally excluded |
| Prepared improvements | Verified | adaptive drafts with deterministic structural review |
| Activation + checkout | Blocked | route works; $99 plan + Stripe test keys absent |
| Transition to paid onboarding | Blocked | depends on checkout |

## Weaknesses to close

- Customer-editable keywords and geographic area.
- AI keyword/prepared-work output that is genuinely adaptive, not fallback.
- Stripe test checkout end-to-end.
- Visual acceptance (ChatGPT).
