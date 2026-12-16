# ULIP Integration Architecture

**Status:** Implementation baseline (MCA first)  
**Date:** 2026-12-17  
**Scope:** Centralized ULIP gateway inside TruckBill Nexus; MCA_03 / MCA_04 / MCA_05 as reference adapters.  
**External exposure / monetization:** Out of scope for this phase.

## 1. Position in TruckBill

ULIP is a dedicated bounded context under `app/Domains/Ulip/`. Operational modules and Internal Admin controllers never call ULIP HTTP endpoints directly. They invoke `UlipGateway` with a server-built `UlipExecutionContext`.

```text
Internal Admin / CRM / future modules
        │
        ▼
   UlipGateway  ──► Access / Purpose / Quota / Audit
        │
        ├── UlipApiRegistry + Adapter (MCA_03…)
        ├── UlipAuthenticationService + UlipTokenManager (Redis)
        └── UlipHttpClient ──► ULIP staging/production
```

## 2. Directory layout

```text
app/Domains/Ulip/
├── Contracts/          UlipApiAdapter, transport interfaces
├── Authentication/     login + Redis token lifecycle
├── Client/             UlipHttpClient
├── Registry/           catalogue + adapter resolution
├── Gateway/            UlipGateway lifecycle
├── Access/             purpose + permission checks
├── Usage/              atomic quotas + attempt counting
├── Audit/              one-year transaction metadata
├── Exceptions/
├── DTOs/
├── Adapters/Mca/       MCA_03 / MCA_04 / MCA_05
├── Support/            CIN/DIN normalization, response helpers
└── Enums/
```

Models live under `app/Models/Ulip/`. Config: `config/ulip.php`. Admin UI: `/admin/ulip/*`.

## 3. Execution lifecycle

1. Build trusted `UlipExecutionContext` (user, optional company/branch/lead, purpose, correlation id).
2. Resolve API from registry (must be implemented + enabled + environment-authorized).
3. Enforce Internal/RBAC **and** API-specific allow flags (global/company/user).
4. Enforce approved purposes (**fail closed** if missing/empty/unknown); production blocks staging-only purposes and MCA CRM purposes unless explicitly enabled.
5. Validate adapter input.
6. Atomically reserve quota (global → company → user daily/monthly). Redis usage counters increment even when a scope is unlimited so mid-period limit changes remain accurate; counters are seeded from durable `ulip_api_usage_daily` after Redis loss.
7. Persist audit attempt (`dispatch_state=quota_reserved`). Audit persistence failure aborts execution.
8. Obtain bearer token (reuse Redis; login lock TTL ≥ connect+request timeout; validate token before recording auth success).
9. Mark `dispatch_initiated` **before** upstream HTTP; then call transport.
10. On HTTP response: `response_received` → parse/normalize → commit quota → `completed`.
11. On timeout/connection loss after initiation: `dispatch_uncertain` / `Uncertain` — **retain** quota; count as dispatched attempt.
12. Release quota only when confirmed not dispatched.
13. Daily usage via PostgreSQL upsert; auth attempts logged separately.
14. Retention: `ulip:archive-audit-logs` archives rows older than ≥365 days; never purges younger rows.

Adapters do not authenticate, enforce quotas, or write audit rows themselves.

## 4. Environments

| TruckBill       | ULIP            | Notes                                                                                |
| --------------- | --------------- | ------------------------------------------------------------------------------------ |
| local / testing | mock transport  | No live calls unless explicitly opted in                                             |
| staging         | ULIP staging    | Separate credentials + Redis namespace                                               |
| production      | ULIP production | Requires credentials **and** `ULIP_PRODUCTION_ENABLED=true` + purpose approval gates |

No runtime user toggle between staging and production.

## 5. Documented ULIP specification discrepancies

From ULIP MCA Integration Requirement v4.0 (18 May 2026) — **do not invent resolutions without staging evidence**:

| Topic               | Observed conflict                                                                        | Implementation stance                                                                         |
| ------------------- | ---------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------- |
| Staging hostname    | Login sample uses `ulip.dpiitstaging.gov.in`; MCA samples use `ulipstaging.dpiit.gov.in` | Configurable `ULIP_BASE_URL` / `ULIP_LOGIN_URL`; document verified host after staging         |
| Request keys        | Examples mix `"cin"` / `"CIN"` and `"DIN"`                                               | Prefer documented curl `--data-raw` keys (`CIN`, `DIN`); keep configurable if staging rejects |
| Obsolete endpoint   | Auth section still references `MCA/01`                                                   | Catalogue registers MCA_03/04/05 only for execution                                           |
| Token lifetime      | “Generally 30 minutes of inactivity”                                                     | Configurable TTL with refresh-on-use; invalidate on 401                                       |
| Response types      | Strings `"null"`, `"true"`/`"false"`, numeric pincode                                    | Normalized in MCA adapters                                                                    |
| Duplicate directors | Sample MCA_04 duplicates                                                                 | Exact-duplicate dedupe; preserve distinct associations                                        |

**Never** reuse example bearer tokens from the PDF.

## 6. Access model (MCA)

- Super Admin or Internal users with explicit `internal.ulip.*` permissions.
- No Company Owner / Branch Operator MCA access.
- CRM lead create/update still requires existing `internal.crm.*` permissions.
- Production CRM “Add to Lead” gated by approved purpose flag (`ulip.mca_crm_purpose_enabled`).

## 7. Consumption rule

Every **dispatched** business API attempt counts (success, no-data, provider error, **uncertain**, retry). Local validation / authz / quota rejection does **not** count. Authentication login calls are tracked separately. Uncertain outcomes keep reserved quota until reconciled.

## 8. Extending with a new API

1. Register row in `ulip_apis` (or seeder) as Pending → Implemented.
2. Implement `UlipApiAdapter`.
3. Wire adapter in the registry service provider.
4. Add permissions / purposes / limits as needed.
5. Add Pest tests + (optional) Internal Admin search UI.
6. Staging verify; update catalogue status. Do **not** change gateway internals.
