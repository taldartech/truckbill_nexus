# Local Development Setup (Cross-OS)

**Authority:** ADR-007 / PO-P1-ADR-007; Phase 1 WS-1  
**Stack:** Laravel 13, PHP 8.5, React + Inertia, PostgreSQL, Redis (phpredis)

## Prerequisites

| Tool           | Notes                                                                                                  |
| -------------- | ------------------------------------------------------------------------------------------------------ |
| PHP 8.5+       | With `pgsql`, `redis` (phpredis), `mbstring`, `openssl`, `tokenizer`, `xml`, `ctype`, `json`, `bcmath` |
| Composer 2     | —                                                                                                      |
| Node.js 22+    | npm included                                                                                           |
| PostgreSQL 16+ | Create databases below                                                                                 |
| Redis 7+       | Default `127.0.0.1:6379`                                                                               |

Works on macOS, Linux and Windows (WSL2 recommended on Windows for PHP extensions and Redis).

## Databases

Create two databases owned by the same role (names match `.env.example` / `phpunit.xml`):

```sql
CREATE USER nexus_user WITH PASSWORD 'change-me';
CREATE DATABASE nexus OWNER nexus_user;
CREATE DATABASE nexus_test OWNER nexus_user;
GRANT ALL PRIVILEGES ON DATABASE nexus TO nexus_user;
GRANT ALL PRIVILEGES ON DATABASE nexus_test TO nexus_user;
```

On PostgreSQL 15+, also grant schema usage on `public` for the role as required by your server policy.

### Disposable PostgreSQL for tests

When the developer PostgreSQL instance cannot host `nexus_test`, `tests/bootstrap.php` honours `NEXUS_TEST_DB_PORT` (plus optional `NEXUS_TEST_DB_HOST`, `NEXUS_TEST_DB_USERNAME`, `NEXUS_TEST_DB_PASSWORD`, defaulting to `nexus_user` / `secret`) and forces `pgsql` + `nexus_test`. A throwaway cluster matching CI (PostgreSQL 18) never touches development data:

```bash
initdb -D /tmp/nexus-pg-test -U postgres --auth=trust -E UTF8
pg_ctl -D /tmp/nexus-pg-test -o "-p 5434 -k /tmp -c listen_addresses=127.0.0.1" -l /tmp/nexus-pg-test/server.log start
psql -h 127.0.0.1 -p 5434 -U postgres -c "CREATE ROLE nexus_user LOGIN PASSWORD 'secret' CREATEDB;" -c "CREATE DATABASE nexus_test OWNER nexus_user;"
NEXUS_TEST_DB_PORT=5434 DB_CONNECTION=pgsql php artisan test --compact tests/Feature/SomeTest.php
pg_ctl -D /tmp/nexus-pg-test stop && rm -rf /tmp/nexus-pg-test
```

Use any free port (5433 is often taken by SSH tunnels).

## Bootstrap

```bash
cp .env.example .env
# Edit DB_* and REDIS_* credentials
# Keep APP_TIMEZONE, APP_SCHEDULE_TIMEZONE, and SUBSCRIPTION_TIMEZONE on Asia/Kolkata. Keep DB_TIMEZONE=UTC. See docs/APPLICATION_TIMEZONE.md.
composer install
php artisan key:generate
php artisan migrate
npm install
npm run build
php artisan serve
```

Or: `composer setup` after `.env` exists with valid PostgreSQL credentials (do not rely on SQLite).

## Configuration baseline (ADR-007)

| Concern                 | Local intent                                                    |
| ----------------------- | --------------------------------------------------------------- |
| `DB_CONNECTION`         | `pgsql`                                                         |
| Cache / queue / session | Redis via `phpredis`                                            |
| Tests (`phpunit.xml`)   | PostgreSQL `nexus_test`; array cache; sync queue; array session |

## Quality checks

```bash
composer test          # Pint, Larastan, Pest on PostgreSQL
npm run types:check
npm run build
```

Default Pest runs use automatic parallel process detection:

```bash
php artisan test --parallel
```

Do not hardcode `--processes`. Laravel/ParaTest detect available CPU resources. Each parallel worker uses an isolated test database (`nexus_test_test_{token}` on PostgreSQL) plus per-worker cache, Redis prefix, session, and storage paths.

Keep these sequential:

- Financial concurrency tests: `php artisan test --group=concurrency`
- Playwright E2E: `playwright.config.ts` uses `workers: 1` because journeys share one `php artisan serve` process and one `nexus_test` database
- MySQL CI grants the disposable test user permission to create per-worker databases before parallel Pest runs
- ParaTest accepts one path argument; MySQL CI therefore runs each certification path in its own `php artisan test --parallel` invocation
- Concurrency-only files such as `InvoiceFinancialConcurrencyTest` stay in the sequential `--group=concurrency` run

## Database seeding

### Production / fresh install (default)

```bash
# Set Internal Super Admin bootstrap credentials in .env first (never commit real values):
# INTERNAL_SUPER_ADMIN_NAME="Super Admin"
# INTERNAL_SUPER_ADMIN_EMAIL=you@example.com
# INTERNAL_SUPER_ADMIN_PASSWORD='a-strong-unique-secret'

php artisan migrate --seed
# Equivalent:
php artisan migrate
php artisan db:seed
```

`DatabaseSeeder` order (idempotent, production-safe):

1. `RbacSeeder` — permissions, Internal/Customer roles, default customer matrix
2. `IndiaGeographySeeder` — 36 States/UTs + cities + GST state codes
3. `PaymentModeSeeder` — Cash, Bank Transfer, UPI, Cheque, NEFT, RTGS, IMPS, Other
4. `GstRateSeeder` — GST 0/5/12/18/28%
5. `TdsReferenceRulesSeeder` — transporter TDS reference rules
6. `SubscriptionCatalogueSeeder` — plans and add-ons (Rules §15)
7. `InternalSuperAdminSeeder` — exactly one initial Internal Super Admin when none exists

Re-running `php artisan db:seed` does **not** reset Super Admin passwords, duplicate masters, or create demo companies.

Owner-specific catalogues (Goods Type, Truck Type, Tyre Layout, Package Type, Expense Categories, Document Type) are **not** global seeds — they belong to an Owner and are created through Owner/Company workflows (or the opt-in demo seeder).

### Demo workspace (local/testing only)

```bash
LOCAL_DEMO_PASSWORD='your-local-secret' \
php artisan db:seed --class=LocalDemoWorkspaceSeeder
```

Never wired into `DatabaseSeeder`. See `docs/engineering/LOCAL_DEMO_DATA_SETUP.md`.

Workflow-specific demo companies (Broker, Partload, OwnFleet) are also opt-in and never wired into `DatabaseSeeder`:

```bash
LOCAL_DEMO_PASSWORD='your-local-secret' \
php artisan db:seed --class=WorkflowDemoCompanySeeder
```

### Secure credential management

- Keep `INTERNAL_SUPER_ADMIN_*` and `LOCAL_DEMO_PASSWORD` out of git.
- Rotate the initial Super Admin password after first login in shared environments.
- Do not print passwords in seeder output or logs.

## Notes

- Registration remains disabled (Fortify features).
- Self-service account deletion and self-service email change are removed (DEC-003 / DEC-006 / DEC-009).
- Audit foundation (WS-4): see `docs/engineering/AUDIT_FOUNDATION.md`. Migrations create `audit_entries` and the isolated `audit_harness_records` test harness table.
- Private files (WS-5): disk `private_files` under `storage/app/private/files` (never publicly served). Local `FILES_SCANNER=pass|fake|reject` only — production refuses those drivers and fails closed until an approved scanner is installed (PO-P1-DEPS). See `docs/engineering/FILE_STORAGE_FOUNDATION.md`.
- Outbox (WS-6): `php artisan outbox:dispatch` claims committed pending rows onto queue `outbox`. See `docs/engineering/OUTBOX_IDEMPOTENCY_FOUNDATION.md`.
- Before TypeScript checks in a clean checkout: `php artisan wayfinder:generate --with-form`.
- Do not commit `.env` or credentials.
