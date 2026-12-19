# Known R2 defect detection results

Benchmark application revision: `4b6daaa589493494e6729fd9c88b7d4e2ac9fe0b`.
Benchmark evidence: `docs/ai-gbp-manager/evidence/r2/2026-12-20-connected-v2/`.
Earlier duplicate-screenshot evidence: `docs/ai-gbp-manager/evidence/r2/2026-12-19-connected/`.

The validator uses general checks; it does not hardcode business names, hashes
or exact messages.

| Defect | Detected | How |
| --- | --- | --- |
| A. Confirmed service still asks for owner confirmation | Automatic (rendered text) | `confirmed_service_asks_confirmation` |
| B. Approved action still offers duplicate preparation | Automatic (rendered text) | `approved_state_offers_preparation` |
| C. Water Heater Repair vs Water heater repair duplicate topics | Automatic (rendered text) | `duplicate_cased_recommendations` |
| D. Failed profile read next to current-profile claims | Automatic (state + rendered text) | `failed_read_next_to_current_claims` |
| E. Summary 55/198 vs delivered 47/167 | Automatic (log/summary reconciliation) | `test_count_mismatch` |
| Earlier screenshots 02 and 03 identical | Automatic (bytes + RMSE) | `duplicate_screenshot_bytes`, `near_identical_screenshots` |

Healthy-case validation is in `healthy-fixture/`; it passes with zero failures.
Visual-only issues (layout, overlap, clipping, mobile readability, contrast by
appearance) require a vision-capable reviewer and are not claimed as visually
verified by this environment.
