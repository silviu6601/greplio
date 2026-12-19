# Evidence validation report

Generated: 2026-12-19T22:58:06.840Z
Evidence: docs/ai-gbp-manager/evidence/qa/2026-12-20-qa-infrastructure

| # | Check | Status | Detail |
|---|-------|--------|--------|
| 1 | manifest_files_present | pass | 21 manifest-referenced evidence file(s) exist. |
| 2 | checksum_verified | pass | 32 files verified against checksums.sha256. |
| 3 | duplicate_screenshot_bytes | pass | 1 identical screenshot group(s) found and documented as legitimate identical states. |
| 4 | near_identical_screenshots | fail | 1 screenshot pair(s) are near-identical (RMSE < 0.01) yet are separate evidence files. |
| 5 | test_count_mismatch | fail | 1 claimed test/assertion count(s) do not match any delivered test log. |
| 6 | duplicate_cased_recommendations | fail | 2 recommendation(s) appear in both title-case and sentence-case, indicating duplicate content. |
| 7 | duplicate_cased_recommendations | fail | 3 recommendation(s) appear in both title-case and sentence-case, indicating duplicate content. |
| 8 | confirmed_service_asks_confirmation | fail | "add water heater repair" is labelled confirmed while a confirmation action is still offered. |
| 9 | sensitive_content | pass | No obvious credentials, keys or long tokens found in text evidence. |
