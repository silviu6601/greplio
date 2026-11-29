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
| `vendor/bin/phpstan analyse` (level 3, 2G single worker) | 1000+ errors (truncated) |
| `vendor/bin/pint --test` | 9 files need formatting |

## PHPUnit failures (representative, from the run tail)

- `GreplioSharedClientTwilioStep20A3Test`: undefined array key `sms_delivery_id`.
- `PaidPilotGoLiveStep44Test`: view error "Attempt to read property name on null"
  in `resources/views/components/plans/one.blade.php`.
- `ReviewReplyDraftServiceTest`: rating-only English reply assertion failed.
- Numerous `PaymentProviders/*ControllerTest` webhook tests and `Filament/*ResourceTest::test_list`
  tests appear in the result cache defects (cumulative across runs).

Known unrelated baseline (from AGENTS.md): `MetricServiceTest` ARPU may fail
(expected 6.67 vs actual 10.0).

## PHPStan

Level 3 yields 1000+ errors (truncated at 1000). Common categories: undefined
Eloquent model properties (missing `@property` annotations) and calling date
methods on strings. Full analysis required `--memory-limit=2G` with a single
worker; default parallelism caused OOM on this host (7.7 GB RAM).

## Pint

9 files require formatting (fixers such as `ordered_imports`,
`no_unused_imports`, `fully_qualified_strict_types`, `unary_operator_spaces`,
`single_quote`). These are pre-existing and were not modified during Phase 0.

## Conclusion

The existing suite is not green (160 failures). Reusable foundations must be
re-verified individually in the clean restart; no pass result is claimed beyond
what was executed above.
