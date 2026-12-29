# Application Timezone — Asia/Kolkata

TruckBill Nexus uses Indian Standard Time for business dates, subscription lifecycle, scheduled business jobs, and user-facing times.

## Previous configuration

The partial migration set the application clock to Asia/Kolkata while leaving the scheduler and subscription clock on UTC.

| Setting                 | Previous value   | Purpose                                                        |
| ----------------------- | ---------------- | -------------------------------------------------------------- |
| `APP_TIMEZONE`          | `Asia/Kolkata`   | Laravel application clock and display timezone                 |
| `APP_SCHEDULE_TIMEZONE` | `UTC`            | Unpinned scheduled jobs kept their previous absolute run times |
| `DB_TIMEZONE`           | `UTC` / `+00:00` | PostgreSQL and MySQL session timezone                          |
| `SUBSCRIPTION_TIMEZONE` | `UTC`            | Subscription lifecycle clock                                   |

## Current configuration

| Setting                 | Value            | Purpose                                                          |
| ----------------------- | ---------------- | ---------------------------------------------------------------- |
| `APP_TIMEZONE`          | `Asia/Kolkata`   | Laravel application clock, `now()`, and default display timezone |
| `APP_SCHEDULE_TIMEZONE` | `Asia/Kolkata`   | Daily and calendar scheduled jobs                                |
| `DB_TIMEZONE`           | `UTC` / `+00:00` | PostgreSQL and MySQL session timezone                            |
| `SUBSCRIPTION_TIMEZONE` | `Asia/Kolkata`   | Subscription quote, trial, and lifecycle clock                   |

`.env.example` sets all three application clocks to `Asia/Kolkata`. The database session stays UTC so naive timestamp columns keep a stable absolute instant.

## Persistence strategy

- Absolute timestamps persist in UTC.
- Eloquent models use `App\Support\Time\PersistsUtcTimestamps`. Reads treat naive database values as UTC. Writes convert to UTC before storage.
- Query-builder `DateTime` bindings are converted to UTC by `App\Database\PostgresConnection` and `App\Database\MySqlConnection`. This covers `DB::table()` writes, bulk updates, and inserts that bypass Eloquent mutators.
- Password reset tokens are read through `App\Auth\Passwords\UtcDatabaseTokenRepository`, which treats the stored `created_at` value as UTC. Laravel would otherwise parse that naive value in Asia/Kolkata and reject a still-valid token.
- Date-only business fields (`lr_date`, invoice date, challan date, expense date, payment date, and similar) store `Y-m-d` and are never shifted by timezone conversion.
- Existing historical timestamps are not rewritten and are not offset by 5 hours 30 minutes.
- JSON serialization keeps the absolute instant. Display formatters convert instants to Asia/Kolkata.
- A UTC value of `2026-12-26 18:30:00` and an IST value of `2026-12-27 00:00:00` are the same instant.

Do not run a data migration that adds 05:30 to stored timestamps.

## Business calendar

`CompanyBusinessClock` resolves company business dates. The default company timezone is Asia/Kolkata.

- After 18:30 UTC, the Indian calendar date is the next day.
- Financial year starts on 1 April. `AccountingPeriodService` opens the Indian financial year from the Asia/Kolkata calendar.
- Dashboard and report filters use the company business date.
- Trip `start_at` filters convert IST day bounds to UTC before querying.
- Subscription quotes, trial end-of-day reminders, and expiry comparisons use `SUBSCRIPTION_TIMEZONE`.

## Scheduler

Business daily jobs run at these Asia/Kolkata times:

| Command                                     | IST schedule  |
| ------------------------------------------- | ------------- |
| `subscription:dispatch-trial-reminders`     | daily 01:15   |
| `subscription:evaluate-lifecycle --storage` | daily 01:30   |
| `subscription:apply-scheduled-changes`      | daily 01:45   |
| `subscription:retry-invoice-emails`         | daily 02:00   |
| `fleet:dispatch-asset-reminders`            | daily 02:30   |
| `ulip:archive-audit-logs`                   | daily 03:20   |
| `tax:reset-transporter-declarations`        | 1 April 00:05 |

`fleet:dispatch-asset-reminders` covers vehicle document and maintenance reminders. Financial-year opening is on demand when accounting screens resolve the current Indian year. Paid renewal reminder windows remain unscheduled until the Product Owner approves them.

`outbox:dispatch`, `communications:recover-stale-processing`, and `support:check-sla` stay interval jobs. Their cadence does not depend on the business timezone.

These commands are idempotent. A timezone switch can make a daily job eligible again on the same calendar day, or delay it until the next IST window. Confirm the last successful run after deployment. Do not run a job twice by hand unless the command is known to be safe to repeat.

## Production environment variables

```env
APP_TIMEZONE=Asia/Kolkata
APP_SCHEDULE_TIMEZONE=Asia/Kolkata
SUBSCRIPTION_TIMEZONE=Asia/Kolkata
DB_TIMEZONE=UTC
```

Keep PostgreSQL and MySQL session timezones on UTC. Do not change the database server timezone to Asia/Kolkata.

## Deployment

1. Set the four environment variables above.
2. Deploy the application code.
3. Run `php artisan config:cache` when the environment uses cached configuration.
4. Restart queue workers, `php artisan schedule:work`, cron, and PHP-FPM so every process loads the new clocks.
5. Confirm `php artisan schedule:list` shows the daily jobs in Asia/Kolkata.
6. Do not migrate or rewrite historical timestamps.

## Rollback

1. Restore the previous environment values only if the release itself is rolled back: `APP_SCHEDULE_TIMEZONE=UTC` and `SUBSCRIPTION_TIMEZONE=UTC`, with `APP_TIMEZONE=Asia/Kolkata` if that release already used the Indian application clock.
2. Restart workers and the scheduler after the rollback.
3. Do not reverse stored timestamps. UTC persistence is unchanged by this migration, so historical instants remain valid after either clock setting.

## Frontend

User-facing dates and times format in Asia/Kolkata, independent of the browser timezone. Date-only strings remain calendar dates. Default "today" values use `todayIsoDate()`. Datetime-local defaults use `nowKolkataDateTimeLocal()`.

## Verification

Local verification on 27 December 2026, disposable PostgreSQL `:5433` and MySQL `:3307`. Developer database `nexus` was not migrated or seeded.

- Original CI failure files plus timezone coverage: 168 passed.
- Password reset, session policy, and timezone follow-up: 77 passed on PostgreSQL; password reset and timezone: 14 passed on MySQL.
- `scripts/verify-local.sh`: composer validate, Pint, PHPStan, frontend check, types, audits, and production build passed. PostgreSQL Pest excluding concurrency: 2,799 passed, 3 skipped. MySQL compatibility filter: 58 passed. PostgreSQL concurrency: 19 passed. MySQL concurrency: 19 passed.

Local commits: `31e41653` (RBAC), `1fb757de` (timezone), `97a1164c` (tests).

Remote CI certification is reported separately after the Product Owner pushes.
