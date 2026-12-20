# Greplio R4.1 evidence — 20 December 2026

Tested implementation: `6bd0e2c938a3515f2dc45065c623f21113106023`
(R4.1 corrections on top of `0df1e0da`).

This increment corrects the R4 P1 defects and completes the missing functional
journeys identified by the independent review `d07d68fe`.

## Key results

- Retained Radiant 7x7 replay: 49 matched cells, 28 changed cells, all 28
  machine-readable changes returned (no 25-row truncation).
- Two genuine separate DataForSEO 10x10 Maps scans for Radiant Plumbing,
  keyword `hvac contractor near me`, same 5000 m extent and 100-point grid.
  Baseline `17:01:54Z`, follow-up `17:04:53Z`, $0.20 each, 100/100 observed.
- Complete 100-cell comparison: 20 changed (9 improved, 11 declined), 80
  unchanged, transparent movement classification.
- Genuine DeepSeek Flash AI generation through the centralized AI Brain:
  one website article and one educational post (tokens and cost recorded) and
  three review reply drafts from a labelled synthetic QA review sample.
- Distinct designed printable materials (business card, table tent, poster,
  receipt insert) plus QR-only PNGs for an isolated QA location carrying
  Radiant's independently confirmed public Google place ID.

## Layout

- `html/` — application-rendered report HTML and PDF from the real 10x10 scans.
- `json/` — complete machine-readable ranking comparison.
- `provider-evidence/` — sanitized raw scan payloads.
- `ai-evidence/` — sanitized AI prompts, outputs, tokens and costs.
- `print-materials/` — designed PDF/PNG and QR-only PNGs.
- `test-logs/` — targeted and full backend suite output.
- `requirement-matrix.md`, `manifest.json`, `checksums.sha256`,
  `costs.json`, `limitations.md`.

No credentials, cookies, tokens, CSRF values or private customer data are
included. No live Google write, review reply, post, offer, event or photo
publication was performed.
