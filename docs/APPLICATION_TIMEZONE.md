# Application Timezone — Asia/Kolkata

TruckBill Nexus uses Indian Standard Time for business dates and user-facing times.

## Configuration

| Setting                 | Value            | Purpose                                                          |
| ----------------------- | ---------------- | ---------------------------------------------------------------- |
| `APP_TIMEZONE`          | `Asia/Kolkata`   | Laravel application clock, `now()`, and default display timezone |
| `APP_SCHEDULE_TIMEZONE` | `UTC`            | Unpinned scheduled jobs keep their previous absolute run times   |
| `DB_TIMEZONE`           | `UTC` / `+00:00` | PostgreSQL and MySQL session timezone                            |
| `SUBSCRIPTION_TIMEZONE` | `UTC`            | Subscription lifecycle clock                                     |

`.env.example` sets `APP_TIMEZONE=Asia/Kolkata` and `APP_SCHEDULE_TIMEZONE=UTC`. Calendar jobs that must follow the Indian business day continue to pin `Asia/Kolkata` on the schedule.

## Persistence contract

- Absolute timestamps continue to persist in UTC.
- Eloquent models use `App\Support\Time\PersistsUtcTimestamps`. Reads treat naive database values as UTC. Writes convert to UTC before storage.
- Date-only business fields (`lr_date`, invoice date, challan date, expense date, payment date, and similar) store `Y-m-d` and are never shifted by timezone conversion.
- Existing historical timestamps are not rewritten and are not offset by 5 hours 30 minutes.
- JSON serialization keeps the absolute instant. Display formatters convert instants to Asia/Kolkata.

## Business calendar

`CompanyBusinessClock` resolves company business dates. The default company timezone is Asia/Kolkata.

- After 18:30 UTC, the Indian calendar date is the next day.
- Financial year starts on 1 April.
- Dashboard and report filters use the company business date.
- Trip `start_at` filters convert IST day bounds to UTC before querying.

## Deployment

1. Set `APP_TIMEZONE=Asia/Kolkata`.
2. Keep database session timezone UTC. Do not change PostgreSQL or MySQL to Asia/Kolkata.
3. Keep `APP_SCHEDULE_TIMEZONE=UTC` unless a job is explicitly pinned to Asia/Kolkata.
4. Restart queue workers and `php artisan schedule:work` / cron after the config change so workers pick up the application timezone.
5. Do not run a data migration that adds 05:30 to stored timestamps.

## Frontend

User-facing dates and times format in Asia/Kolkata, independent of the browser timezone. Date-only strings remain calendar dates. Default "today" values use `todayIsoDate()`.
