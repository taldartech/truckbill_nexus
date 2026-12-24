# Operations Runbook (WS-7)

**Stack:** Laravel 13, PostgreSQL, Redis (phpredis), queue workers

## Application troubleshooting

1. Confirm `.env` has valid `APP_KEY`, `DB_*`, `REDIS_*`, `QUEUE_CONNECTION`.
2. Check logs: `storage/logs/laravel.log` (or configured channel).
3. Correlate requests/jobs with `X-Correlation-ID` / log field `correlation_id`.
4. Do not paste passwords, tokens, or full auth headers into tickets.

## Liveness vs readiness

| Endpoint            | Purpose                                                 |
| ------------------- | ------------------------------------------------------- |
| `GET /up`           | Framework liveness                                      |
| `GET /health/ready` | Readiness: database, redis, queue config, outbox counts |

Ready responses never include credentials. `503` means degraded.

## Database connectivity

```bash
php artisan db:show
php artisan migrate --force
```

If health reports `database unreachable`, verify PostgreSQL is listening and `DB_*` credentials.

## Redis connectivity

```bash
redis-cli -h "$REDIS_HOST" -p "$REDIS_PORT" ping
```

Queue/cache/session depend on Redis in non-test environments (`ADR-007`).

## Queue worker restart

```bash
php artisan queue:work redis --queue=outbox,default --sleep=1 --tries=1
# graceful restart after deploy:
php artisan queue:restart
```

Transactional emails are queued after commit on `default` and declare their own retries (5 attempts with backoff), which override the worker `--tries=1` default. The scheduler must run (`php artisan schedule:work` or a `schedule:run` cron) so `outbox:dispatch` moves outbox rows onto the `outbox` queue every minute.

## Failed job investigation

```bash
php artisan queue:failed
php artisan queue:retry {id}
```

Inspect payloads carefully; redact secrets before sharing. Prefer application `LogRedactor` patterns.

## Outbox recovery

```bash
php artisan outbox:dispatch
php artisan outbox:dispatch --limit=50
```

Stuck `processing` rows (worker crash): after TTL investigation, reset eligible rows to `pending` with a future `available_at` only with operator judgment. `dead` rows need root-cause fix before replay.

## Pending private-file cleanup

Retry with `PrivateFileService::cleanupReplaced()` for rows where `pending_cleanup = true`. Do not delete objects without matching metadata. See `FILE_STORAGE_FOUNDATION.md`.

## Log correlation

1. Capture `X-Correlation-ID` from the HTTP response or client request.
2. Search logs for `correlation_id`.
3. Follow the same id on outbox messages and `ProcessOutboxMessageJob` context.

## Subscription invoice PDF rendering

Subscription invoice preview, browser print, PDF download, and email attachments use the approved HTML layout rendered by Headless Chrome. If Chrome cannot render, the application logs `Headless Chrome PDF rendering failed` / `Subscription invoice PDF rendering failed` and returns HTTP 503. It does not emit the older Unified PDF layout.

Production must keep debug off:

```bash
# In the server .env
APP_ENV=production
APP_DEBUG=false
```

Install Chrome or Chromium and the libraries PHP-FPM needs to launch it:

```bash
# Debian/Ubuntu example. Prefer the distro package that installs a real binary under /usr/bin or /opt.
sudo apt-get update
sudo apt-get install -y google-chrome-stable fonts-liberation fonts-noto-core \
  libnss3 libatk-bridge2.0-0 libgtk-3-0 libx11-xcb1 libxcomposite1 libxdamage1 \
  libxrandr2 libgbm1 libasound2t64 libxshmfence1
# If Google Chrome is unavailable:
# sudo apt-get install -y chromium-browser
```

Configure the binary if auto-detection is not enough, then refresh Laravel:

```bash
sudo -u www-data test -x /usr/bin/google-chrome || sudo -u www-data test -x /usr/bin/chromium
# Optional in .env:
# PRINT_CHROME_BINARY=/usr/bin/google-chrome
# PRINT_CHROME_TIMEOUT=45
# PRINT_CHROME_NO_SANDBOX=true

php artisan config:clear
php artisan config:cache
php artisan queue:restart
sudo systemctl reload php8.5-fpm || sudo systemctl reload php-fpm
```

Verify rendering as the web-server user and the queue-worker user, not only from an interactive shell:

```bash
# Replace www-data / nginx with the actual PHP-FPM and worker accounts.
sudo -u www-data HOME=/tmp /usr/bin/google-chrome --headless=new --disable-gpu --no-sandbox \
  --print-to-pdf=/tmp/truckbill-chrome-smoke.pdf --no-pdf-header-footer about:blank
sudo -u www-data php artisan tinker --execute 'echo app()->environment(), " debug=", (int) config("app.debug"), PHP_EOL;'

# Confirm a downloaded invoice PDF contains "Invoice Number:" and "www.truckbill.in",
# and does not contain "EMAILED" or "AMOUNT IN WORDS".
```

After each deploy, repeat `php artisan config:cache`, `php artisan queue:restart`, and the web-user Chrome smoke test. Search `storage/logs/laravel.log` for the Chrome failure reason if invoice PDF download returns 503.

## Safe diagnostics

Never log or share: passwords, access tokens, session secrets, API keys, encryption keys, full `Authorization` headers, uploaded document contents, or unnecessary personal data.
