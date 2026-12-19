# Baseline Tests

Date: 2026-11-30. All commands were executed on the isolated test database.

## Environment isolation

`phpunit.xml` sets `APP_ENV=testing`, `CACHE_DRIVER=array`, `QUEUE_CONNECTION=sync`,
`SESSION_DRIVER=array`, `MAIL_MAILER=array`, and a separate `greplio_testing`
database. No provider writes, real mail/SMS, billing actions, or scheduler runs
were triggered.

## Results

| Check | Result |
| --- | --- |
| `composer validate --no-check-publish` | `composer.json is valid` |
| `php artisan route:list --json` | 489 routes (451 GET, 39 POST, 1 DELETE) |
| `php artisan schedule:list` | 37 scheduled commands |
| `php artisan migrate:status` | 236 ran, 0 pending |
| `php artisan test --compact` | 160 failed, 2 skipped, 4681 passed (21913 assertions), 1576.89s |
| `vendor/bin/pint --test` | 9 files need formatting |

## PHPUnit failures (representative, from the run tail)

- `GreplioSharedClientTwilioStep20A3Test`: undefined array key `sms_delivery_id`.
- `PaidPilotGoLiveStep44Test`: view error "Attempt to read property name on null"
  in `resources/views/components/plans/one.blade.php`.
- `ReviewReplyDraftServiceTest`: rating-only English reply assertion failed.
- Numerous `PaymentProviders/*ControllerTest` webhook tests and `Filament/*ResourceTest::test_list`
  tests appear in the result cache defects (cumulative across runs).

Known unrelated baseline (from AGENTS.md, corrected 2026-12-19):
`MetricServiceTest::test_average_revenue_per_user` is order-dependent. In the
full suite it can fail with `Failed asserting that 10.0 matches expected 0.51`
at the same `assertEquals($result, 10.00)` assertion. In isolation it passes.
The earlier `6.67` note was a documentation error; the observed assertion
output is `0.51`.

## PHPStan

Removed in Phase 1 (see PHASE-1-SUMMARY.md). PHPStan/Larastan are no longer part
of the project; Laravel Pint and PHPUnit remain the verification tools.

## Pint

9 files require formatting (fixers such as `ordered_imports`,
`no_unused_imports`, `fully_qualified_strict_types`, `unary_operator_spaces`,
`single_quote`). These are pre-existing and were not modified during Phase 0.

## Conclusion

The existing suite is not green (160 failures). Reusable foundations must be
re-verified individually in the clean restart; no pass result is claimed beyond
what was executed above.
