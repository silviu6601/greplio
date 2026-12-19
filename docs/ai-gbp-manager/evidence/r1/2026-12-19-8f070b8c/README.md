# R1 remediation evidence index

- Implementation/tests revision: `8f070b8c7d707ef11d8f66b821dfc63d922e9a82`
- Review baseline: `8f6904b0cb4c529936372b8bb1db923d783a462f`
- Evidence generated: 2026-12-19 UTC

The complete sanitized binary bundle is stored as a private GitHub release:

- Release tag: `r1-remediation-8f070b8c`
- ZIP: `greplio-r1-remediation.zip`
- SHA-256: `2efcdfe5eb56b459ab5811da6879b542591411e34af10cb3442bca0598c084b6`

The bundle contains retained-evidence HTML reports, matching PDFs, sanitized
JSON exports, 320/390/768/1440 screenshots and test logs. It was generated
from stored real provider evidence with `--presentation-only`; no provider or
AI call was made for those replays.

This Git folder intentionally keeps the index and checksums only. Committing
73 MB of binary reports directly to the repository is unnecessary and would
make the branch history unnecessarily large.

## Blocked checks

- Fresh unseen-business provider run: blocked by total public testing budget
  exhaustion (`$98.08896` committed against the `$56` total cap).
- DEV deployment and signed `dev.greplio.com` URL: unavailable; no DEV
  deployment credentials exist in this environment.
- Visual and independent acceptance: remains with the separate ChatGPT review.

