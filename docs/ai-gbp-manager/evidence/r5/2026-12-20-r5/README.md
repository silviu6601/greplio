# Greplio R5 implementation evidence

Release R5 · Recurring growth intelligence and commercial readiness.

- Starting revision: `9270f6e72631b18f950e0167ad7fcd1638152e6a`
- Tested implementation revision: `53108a2ba834f19c843236b945eee7d4fbc780d0`
- Evidence revision: see the pinned evidence commit in RELEASE-CHECKPOINTS.md.
- Deployed revision: not established in this environment (see `limitations.md`)

This package corrects the two R5 integration entry defects already confirmed
by the independent R4.1 review (report measurement-scope inconsistency and
ranking comparator truncation/identity defects are covered by the earlier
comparator work), completes the first recurrence and commercial scaffolding
for R5-01/02/03, and records the remaining externally blocked gates.

## Contents

- `requirement-matrix.md` — requirement-to-evidence matrix.
- `html/radiant-r5-report.html` — application-generated corrected Radiant report.
- `pdf/radiant-r5-report.pdf` — same report rendered as PDF.
- `json/radiant-r5-measurement.json` — headline, per-keyword, history and comparison.
- `print-materials/` — four designed PDF/PNG review materials plus QR-only PNG.
- `test-logs/r5-targeted.log` — targeted regression run.
- `limitations.md` — honest remaining limitations.

The headline now reports the latest authoritative 10×10 measurement
(51/100 top three, 94/100 top ten, average 4.67) instead of pooling three
historical 49-point scans with two new 100-point scans. Historical scans and
the 10×10 baseline are retained separately.
