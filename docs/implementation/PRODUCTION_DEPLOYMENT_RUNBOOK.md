# Production Deployment Runbook

**Status:** Application runbook (no secrets; no automatic production deploy)  
**Stack:** Laravel 13 / PHP 8.5 / React+Inertia / PostgreSQL / Redis / AWS-aligned hosting  
**Last updated:** 2026-12-08

## 1. Infrastructure prerequisites

| Component           | Requirement                                                                   |
| ------------------- | ----------------------------------------------------------------------------- |
| Application runtime | PHP 8.5+ with required extensions; Composer; Node 22+ for build               |
| Web                 | HTTPS termination (ALB / CloudFront); `APP_URL` matches public origin         |
| Database            | Managed PostgreSQL; private subnet; automated backups enabled                 |
| Cache / queues      | Redis (ElastiCache or equivalent) for cache, sessions (if configured), queues |
| Workers             | Supervisor/systemd (or container sidecars) for `queue:work`                   |
| Scheduler           | Single leader running `php artisan schedule:run` every minute                 |
| Object storage      | S3-compatible disk for documents/uploads (`FILESYSTEM_DISK`)                  |
| Observability       | Application logs to CloudWatch (or equivalent); health endpoint monitored     |

Do not store production secrets in Git. Use the host secret manager / environment injection.

## 2. Environment configuration (checklist)

Set and verify (values never committed):

- `APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY`
- `APP_URL` (`https://...` — `AppServiceProvider` enforces `URL::forceScheme('https')` in production when `APP_URL` is HTTPS)
- `APP_TIMEZONE=Asia/Kolkata`, `APP_SCHEDULE_TIMEZONE=Asia/Kolkata`, `SUBSCRIPTION_TIMEZONE=Asia/Kolkata`, `DB_TIMEZONE=UTC` (see `docs/APPLICATION_TIMEZONE.md`)
- `DB_*` PostgreSQL credentials / SSL mode
- `REDIS_*`, `CACHE_STORE`, `QUEUE_CONNECTION`, `SESSION_DRIVER`
- `SESSION_SECURE_COOKIE` defaults to `true` in `config/session.php` when `APP_ENV=production` or `APP_URL` is HTTPS (`http_only=true`, `same_site=lax`)
- `MAIL_*`, SMS/WhatsApp provider keys when approved; keep `COMMUNICATIONS_ALLOW_SANDBOX=false` in production (fail-closed)
- Razorpay: configure Key ID / Key Secret / Webhook Secret per deployment via Administration (`payment_gateway_configs`) or environment injection — no application Test/Live mode selector; keep fake/simulated gateways disabled; do not claim merchant settlement until live evidence exists
- GST / e-Invoice / ULIP credentials only when statutory integrations are approved

Session security: secure cookies, HTTPS-only, SameSite as approved architecture.

## 3. Deployment sequence

1. Install PHP dependencies: `composer install --no-dev --optimize-autoloader`
2. Install JS dependencies: `npm ci`
3. Generate Wayfinder (if required in pipeline): `php artisan wayfinder:generate --with-form --no-interaction`
4. Build frontend: `npm run build`
5. Sync environment / secrets
6. Run migrations: `php artisan migrate --force`
7. Cache config/routes/views as applicable: `php artisan config:cache`, `route:cache`, `view:cache`
8. Restart queue workers (rolling) so they pick up new code
9. Confirm scheduler leader is healthy
10. Run health checks (HTTP + queue depth + DB connectivity)

### Seeder safety

- Never run demo seeders against production.
- `DatabaseSeeder` must not create demo logins in production.
- Prefer empty tenant bootstrap; Owner creates companies through product flows.

## 4. Queue and scheduler

- Workers: `php artisan queue:work --sleep=1 --tries=3` (tune per environment)
- Failed jobs: monitor `failed_jobs`; retry with `queue:retry` after root-cause fix
- Scheduler: cron `* * * * * php /path/to/artisan schedule:run`
- After deploy: graceful worker restart (`queue:restart`)

## 5. Backup and restore

| Item           | Policy                                                                                         |
| -------------- | ---------------------------------------------------------------------------------------------- |
| PostgreSQL     | Automated snapshots + point-in-time recovery as configured on the managed service              |
| Object storage | Versioning / replication per AWS bucket policy                                                 |
| Restore drill  | Document last successful restore test date; do not claim certification without evidence        |
| Rollback       | Redeploy previous release artifact; `migrate` forward-only — do not rewrite applied migrations |

## 6. Post-deployment verification

- Login (Owner + Branch user)
- Subscription overview for a known company
- Create/read one operational document in an entitled module
- Invoice print preview (non-SAMPLE for finalized docs)
- Queue: dispatch a no-op / notification and confirm processing
- Health endpoint returns OK

## 7. External providers

| Provider               | Production readiness note                                                                              |
| ---------------------- | ------------------------------------------------------------------------------------------------------ |
| Razorpay               | Live charging blocked until PO approval; app must not silently use Fake gateway in production          |
| GST / e-Invoice        | External statutory dependency — do not fabricate IRN/QR                                                |
| E-Way Bill / ULIP      | External — document credential and approval state                                                      |
| Email / SMS / WhatsApp | Configure providers; credits follow subscription ledgers. WhatsApp: see `docs/WHATSAPP_INTEGRATION.md` |

## 8. Incident recovery (summary)

1. Freeze deploys; capture logs and failing job IDs
2. Restore service (rollback release or scale workers)
3. For data incidents: restore DB/PITR per runbook; validate financial invariants
4. Communicate Owner/PO; record postmortem

## Related registers

- `docs/implementation/PRODUCTION_READINESS_REGISTER.md`
- `docs/implementation/FINAL_PRODUCTION_COMPLETION_REGISTER.md`
