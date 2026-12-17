# ULIP Architecture & Configuration

**Status:** Simplified integration layer (not an API management platform)  
**Baseline commits:** `46361349` … `2adbc4c7`

## Essential components

| Component         | Responsibility                                        |
| ----------------- | ----------------------------------------------------- |
| `UlipClient`      | Authentication, token reuse, HTTP transport           |
| `UlipGateway`     | Access validation, API execution, transaction logging |
| `UlipApiRegistry` | Catalogue resolution + adapter registration           |
| API adapters      | Request validation, payload build, response mapping   |

Supporting pieces: `UlipAccessService` (RBAC + approved purposes), `UlipAuditService` (request logs), Redis token cache with login lock.

## Environment configuration

Preferred deployment secrets:

- `ULIP_BASE_URL`
- `ULIP_USERNAME`
- `ULIP_PASSWORD`

Also required for operational gates (not “technical knobs”):

| Variable                       | Purpose                                                     |
| ------------------------------ | ----------------------------------------------------------- |
| `ULIP_ENABLED`                 | Master module switch                                        |
| `ULIP_PRODUCTION_ENABLED`      | Explicit production dispatch authorization (SOP)            |
| `ULIP_MCA_CRM_PURPOSE_ENABLED` | Production CRM MCA actions                                  |
| `ULIP_LOGIN_URL`               | Optional — only when auth host differs from `ULIP_BASE_URL` |
| `ULIP_PROXY_URL`               | Optional local SOCKS5 (`socks5h://127.0.0.1:1080`) via SSH  |

Staging vs production is derived from `APP_ENV` via `UlipEnvironment::fromApp()`. There is **no** runtime environment switch.

Technical defaults (not env-configurable): connect/request timeouts, token TTL (~25 min), TLS verify, audit retention (≥365 days).

### Removed configuration

Manual ULIP environment selection, `ULIP_FORCE_MOCK`, configurable token lifetime/sliding refresh, Redis prefixes, timeouts, retries, quota timezone, audit retention env, and other redundant knobs.

### Transport rules

- Automated tests bind `MockUlipTransport` when `APP_ENV=testing`.
- Production never silently falls back to mock.
- Missing credentials outside mock → clear unavailable / authentication-failed result.
- Optional `ULIP_PROXY_URL` applies only inside `UlipHttpClient` (auth + all APIs); empty = direct. Proxy failures do not fall back to a direct path.

## Request lifecycle

1. Module / credentials / production gate / catalogue / RBAC / purpose checks.
2. Adapter validation.
3. Persist audit attempt (`prepared`).
4. Resolve bearer token (reuse Redis cache; login lock for concurrent auth).
5. Mark `dispatch_initiated`, then HTTP POST.
6. Parse via adapter; complete audit (`completed` / `dispatch_uncertain` / etc.).
7. On provider 401: invalidate token once and retry.

Timeouts after dispatch initiation are recorded as **uncertain** with `was_dispatched=true` (never as undispatched).

## Database (active)

- `ulip_apis` — catalogue (16 codes; enable/disable for implemented APIs)
- `ulip_api_requests` — transaction metadata (SOP retention ≥ 1 year)

Dropped from active use (safe migration `2026_12_17_060000_*`): quota reservations, daily usage aggregates, API permission rows, API limit rows.

## Admin UI

Internal Team only:

1. MCA Search
2. API Catalogue
3. Request Logs

## Extending with a new API

See `docs/ULIP_DEVELOPER_GUIDE.md`.
