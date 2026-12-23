# Package 1 — production integration factual verification

Business: **Handyman Service & Apartment Repair & Property Maintenance & Electrician & Plumber & Painter | Vlad Can Fix Anything In NYC**

Report UUID: `5666e317-df9e-431c-80c1-c634fc3acfb3`

Measurement date: **23 December 2026** · genuine 10×10 coordinate scans

## Verified facts

- Audited listing: 158 W 72nd St, New York, NY 10023; place ID
  `ChIJna-z0TJZwokRbQ5OlIo_Q1w`.
- The report used the real application pipeline: public discovery, profile
  verification, service intelligence and 10×10 Google Maps coordinate scans.
- The generated `search_visibility` contains 100-point geographic scans at
  rows=10, columns=10, depth 20, desktop, English, US.
- Provider cost for this report: USD 0.419400. No AI cost was settled for this
  report because deterministic fallback was used after the conservative
  validator.
- The page renders the owner-first V3.0.1 structure, not the static
  Vlad-specific prototype: personalized opening, customer decision factors,
  visibility, competitor comparison, three moves, monthly value, break-even
  calculator, service questionnaire and get-started.

## Reuse and provenance

- Existing `ProspectReportPresentation`, `LocalVisibilityService`,
  `ReportSnapshot`, `StandaloneReportHtml` and the public report route were
  reused. The existing detailed technical report remains available with
  `?detailed=1`.
- No hardcoded Vlad content was added to the template.
- No PDF, billing, production or Google publishing functionality was added.

## Not completed in this package

- Fresh 10×10 reports for the independent plumber, dental, restaurant and
  performing-well controls were not completed in this pass. The benchmark run
  completed the Vlad report and was still processing Roto-Rooter when it was
  stopped. Those four reports remain a mandatory delivery gap.
