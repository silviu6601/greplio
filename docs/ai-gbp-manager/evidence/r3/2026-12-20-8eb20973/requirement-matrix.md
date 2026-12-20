# R3 requirement-to-evidence matrix

Implementation SHA: `8eb209731868b45ddd24f33d5397ff06d63213c5`

| ID | Expected result | Observed result | Evidence | Status |
| --- | --- | --- | --- | --- |
| R3-01 | Provider capabilities verified against docs and adapters | Matrix updated with implemented/documented/unverified statuses; service-list write remains externally unverified | `../R3-PROVIDER-CAPABILITY-MATRIX.md` | IMPLEMENTED AND PARTIALLY VERIFIED |
| R3-02 | Approved service change executes through one authoritative path with exact read-back | Simulated execution preserved Drain Cleaning + Emergency Plumbing and added Water Heater Repair; read-back matched and state persisted after reload | `html/sim-verified-after-reload.html`, `json/business-action-final.json` | IMPLEMENTED AND VERIFIED IN SIMULATION |
| R3-03 | Duplicate execution, stale state and customer data protected | Guard refuses non-allowlisted locations; duplicate simulated execution is idempotent; stale provider state is rejected; production/CLI guard tests pass | `test-logs/r3-targeted.txt`, `test-logs/full-suite.txt` | IMPLEMENTED AND VERIFIED IN SIMULATION |
| R3-04 | Safe fields share the approval/execution boundary | Registry/payload builder already bridge service list, description, categories, attributes, hours and links; no unsupported field fabricated | `html/sim-prepared.html` | IMPLEMENTED AND PARTIALLY VERIFIED |
| R3-05 | Two genuine provider-backed ranking snapshots and comparison | Two 7x7 DataForSEO Maps scans of Radiant (same fingerprint) compared: top-3 21 -> 24, top-10 40 -> 44 | `provider-evidence/ranking/ranking-comparison.json` | IMPLEMENTED AND VERIFIED WITH REAL DATA |
| R3-DEV | Real authenticated DEV desktop/mobile | NeoQRcode dashboard and Profile Growth Plan captured at 1440 and 390; profile URL persisted after reload | `html/dev-profile-desktop-1440.html`, `screenshots/01-dev-dashboard-mobile-390.jpg` | IMPLEMENTED AND VERIFIED WITH REAL DATA |
| R3-SIM | Complete controlled workflow through the real browser | Prepare -> approve -> run simulated execution -> reload captured | `html/sim-before-prepare.html` through `html/sim-verified-after-reload.html` | IMPLEMENTED AND VERIFIED IN SIMULATION |

Status vocabulary: `IMPLEMENTED AND VERIFIED WITH REAL DATA`,
`IMPLEMENTED AND VERIFIED IN SIMULATION`, `IMPLEMENTED BUT PARTIALLY VERIFIED`,
`EXTERNALLY BLOCKED`, `FAILED`, `NOT IMPLEMENTED`, `NOT APPLICABLE`.

An operation that has not been confirmed by an independent provider read-back is
never labelled verified on Google.
