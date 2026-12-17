# ULIP Deployment Guide

## Environment variables

```env
ULIP_ENABLED=true
ULIP_BASE_URL=https://www.ulipstaging.dpiit.gov.in
# ULIP_LOGIN_URL=   # only if auth host differs from BASE_URL
ULIP_USERNAME=...
ULIP_PASSWORD=...
ULIP_PRODUCTION_ENABLED=false
ULIP_MCA_CRM_PURPOSE_ENABLED=false
```

`APP_ENV` selects the audit environment label (`staging` / `production` / `testing`→mock). Deployments must use separate credentials and approved endpoints — never runtime switching.

## Production checklist

1. India-based hosting and provider IP allowlisting completed.
2. `ULIP_PRODUCTION_ENABLED=true` only after authorization.
3. Credentials present; module enabled.
4. `ULIP_MCA_CRM_PURPOSE_ENABLED` only after approved MCA CRM use-case.
5. Scheduler runs `ulip:archive-audit-logs` daily.
6. Confirm Redis available for token cache / login lock.

## Removed variables

`ULIP_ENVIRONMENT`, `ULIP_FORCE_MOCK`, token TTL/sliding refresh, Redis prefix, connect/request timeout, retry counts, quota timezone, configurable audit retention, and related feature switches.
