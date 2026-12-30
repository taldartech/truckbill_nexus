# ULIP Deployment Guide

## Environment variables

```env
ULIP_ENABLED=true
ULIP_BASE_URL=https://www.ulipstaging.dpiit.gov.in
# ULIP_LOGIN_URL=   # only if auth host differs from BASE_URL
ULIP_USERNAME=...
ULIP_PASSWORD=...
# ULIP_PROXY_URL=socks5h://127.0.0.1:1080   # local SSH tunnel only; leave empty on the whitelisted host
ULIP_PRODUCTION_ENABLED=false
ULIP_MCA_CRM_PURPOSE_ENABLED=false
```

`APP_ENV` selects the audit environment label (`staging` / `production` / `testing`→mock). Deployments must use separate credentials and approved endpoints — never runtime switching.

`ULIP_PROXY_URL` is optional and intended for **authorized local sandbox development** when ULIP has allowlisted the AWS instance outbound IP. It applies only inside `UlipService` (authentication + all APIs). Do not set it on production app servers that already egress from an approved IP. See `docs/ULIP_DEVELOPER_GUIDE.md`.

Customer GST, E-Way Bill, SARATHI/TGSARATHI, Udyam, FASTag, and toll production purposes stay off in `config/ulip.php`. They are not environment variables. Enable a customer purpose only after that use case is authorized.

## Production checklist

1. India-based hosting and provider IP allowlisting completed.
2. `ULIP_PRODUCTION_ENABLED=true` only after authorization.
3. Credentials present; module enabled.
4. `ULIP_MCA_CRM_PURPOSE_ENABLED` only after approved MCA CRM use-case. Customer GST, E-Way Bill, SARATHI, and Udyam production purposes remain config-gated until separately authorized.
5. Scheduler runs `ulip:archive-audit-logs` daily. `ulip:sync-trip-tolls` runs only when `ulip.fastag_auto_sync_enabled` is true.
6. Confirm the application cache store is available for the ULIP token cache and login lock (`CACHE_STORE=redis` in the documented deployment).

## Removed variables

`ULIP_ENVIRONMENT`, `ULIP_FORCE_MOCK`, token TTL/sliding refresh, Redis prefix, connect/request timeout, retry counts, quota timezone, configurable audit retention, and related feature switches.
