# Test results (27 December 2026, DEV)

- Full application suite: **1,302 passed**, 7,744 assertions.
- Concurrency: two real processes with separate database connections; each identical request sent once; a shared cap not exceeded (`tests/Feature/DataForSeoConcurrencyTest.php`).
- Duplicate prevention, safeguards, pending and reconciliation: `tests/Feature/DataForSeoPurchaseLedgerTest.php`. Rendering ten times buys nothing: `tests/Feature/GrowthReportTest.php`.
- Browser (Chromium, generated test report, 1440/768/390/320): 3×3 draws 9 markers and 5×5 draws 25, totals match, no page errors, no horizontal overflow. The full browser script over stored reports was **not** rerun, because stored reports were not regenerated.
- DEV migration: full backup taken first; row counts of existing tables unchanged apart from the migrations record; `provider_purchases` created with its unique index. Rollback and re-apply rehearsed on the test database.
