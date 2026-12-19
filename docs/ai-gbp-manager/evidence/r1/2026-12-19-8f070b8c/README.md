# R1 remediation evidence — direct review artifacts

This folder makes the existing R1 remediation results directly inspectable
through the Git repository. It does not replace the full private release
bundle; it contains the essential sanitized review files and browser
interaction evidence.

## Revisions

- Tested implementation revision: `8f070b8c7d707ef11d8f66b821dfc63d922e9a82`
- Evidence delivery revision: `ec1bcea65e8992042073d350e2afef1bde048766`
- Independent review checkpoint: `ad12fd9f83cd2f8493fd764012af4a0ea5893bd6`
- Branch head when browser captures were taken:
  `aaa5699dc14b70e1d292aa1d3c8c4f4aada7ca06`

The HTML, PDF and analytical JSON files were generated from retained real
provider evidence with `--presentation-only`; no provider or AI call was made
for those replays. The browser-journey screenshots were captured against the
local development application at the branch head above. Between `8f070b8c`
and the branch head, only `ProspectBudgetService`, its tests and release
documentation changed; the report presentation path is unchanged.

## Contents

- `roto-rooter-plumbing-water-cleanup/` — self-contained HTML, PDF, sanitized
  analytical JSON and section screenshots.
- `lincoln-park-zoo/` — same artifact set.
- `the-art-institute-of-chicago/` — same artifact set.
- `browser-journey/` — search screen, report opening, expanded evidence,
  calculator interaction and CTA evidence.
- `test-logs/` — full suite, targeted and report-rendering logs.
- `manifest.json` — requirement-to-evidence mapping.
- `checksums.sha256` — SHA-256 of the individual review files committed here.

The complete full-resolution bundle remains the existing private GitHub
release:

- Release tag: `r1-remediation-8f070b8c`
- ZIP: `greplio-r1-remediation.zip`
- SHA-256:
  `2efcdfe5eb56b459ab5811da6879b542591411e34af10cb3442bca0598c084b6`

The older recovered archive is preserved for before-and-after comparison:

- ZIP: `greplio-r1-unified-plan-evidence-v2.zip`
- SHA-256:
  `afdac38bccf6b68b2d35fea5f401849ec562366e5679f9bcb0e082c13d44b2a5`

## Evidence status

R1 remains open and is not self-accepted. Visual, runtime and independent
acceptance remain with the separate ChatGPT review.
