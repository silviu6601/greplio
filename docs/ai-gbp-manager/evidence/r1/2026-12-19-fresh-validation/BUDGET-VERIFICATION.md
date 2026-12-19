# Budget verification

The owner-authorized shared development ceiling is `$100.00` per application
day. It is enforced by `App\Services\TestingSpend` when the application runs
in `local`, `dev`, `development`, `test` or `testing`.

## Effective local configuration

```text
APP_ENV=local
profile_audit.shared_test_budget=true
services.prospect_intelligence.daily_cost_limit_usd=100000.00 (database admin override)
services.prospect_intelligence.total_cost_limit_usd=1000000.00 (database admin override)
services.ai_brain.budgets.daily=25.00
```

The database admin override does not bypass the shared development ceiling:
when `TestingSpend::active()` is true, `ProspectBudgetService` and
`BudgetGuard` use the shared daily ceiling instead of the admin/production
limits.

## Observed combined development commitment

```text
Non-AI prospect audit reservations today   $1.065680
AI committed today                        $1.517484
Combined                                  $2.583164
```

This is below the `$100.00` ceiling.

## Isolation checks

- `phpunit.xml` keeps the shared test ceiling disabled for ordinary tests so
  production-policy regression tests still exercise the production limits.
- The new integration test explicitly enables the shared ceiling and verifies
  public, internal and AI reservations use the same day limit.
- AI reservations in `prospect_budget_reservations` are excluded from the
  audit sum in `TestingSpend` because they are already counted by
  `BudgetGuard::committedToday()`. This prevents double counting the same AI
  operation.

## Test results

- `test-logs/prospect-intelligence.txt`: 26 passed, 165 assertions.
- `test-logs/budget-related.txt`: 5 passed, 12 assertions.
