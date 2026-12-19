# ULIP Database Schema (Simplified)

## Active tables

### `ulip_apis`

API catalogue: code, name, category, implementation status, enabled flag, approved purposes, consumer types, upstream path, production authorization markers. Execution paths are defined in `UlipService`.

### `ulip_api_requests`

Transaction metadata: attempt/execution ids, API code, user/company/lead refs, purpose, environment, timestamps, dispatch state, HTTP status, duration, sanitized error fields, authentication-call flag, archive marker.

Raw ULIP bodies and secrets are **not** stored.

## Dropped (migration `2026_12_17_060000_drop_ulip_quota_and_permission_tables`)

- `ulip_quota_reservations`
- `ulip_api_usage_daily`
- `ulip_api_limits`
- `ulip_api_permissions`
- Columns `ulip_apis.default_daily_limit` / `default_monthly_limit`

Historical request logs are preserved. Usage statistics are queried from `ulip_api_requests`.
