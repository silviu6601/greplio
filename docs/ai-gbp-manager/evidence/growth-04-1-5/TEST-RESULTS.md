# Test results

Run on the exact final application revision `7d46b922`.

- Full PHPUnit suite: **1574 tests, 9173 assertions, 0 failures** (`vendor/bin/phpunit --no-coverage`).
- Pint: passed on all changed files (`vendor/bin/pint --dirty`).

Targeted files (all green):

- `tests/Unit/DataForSeoClientTest.php`
- `tests/Unit/InternationalCategoryResolutionTest.php`
- `tests/Feature/DataForSeoPurchaseLedgerTest.php`
- `tests/Feature/KeywordLifecycleTest.php`
- `tests/Feature/KeywordRelevanceTest.php`
- `tests/Feature/KeywordSeedDiscoveryTest.php`
- `tests/Feature/ApiFirstKeywordDiscoveryTest.php`
- `tests/Feature/ContinuousIntelligenceTest.php`
