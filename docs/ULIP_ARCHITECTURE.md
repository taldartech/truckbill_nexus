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
3. Enforce Internal/RBAC permissions and approved purpose.
4. Validate adapter input.
5. Atomically reserve quota (global → company → user daily/monthly).
6. Obtain bearer token (reuse Redis; lock concurrent login).
7. Dispatch via HTTP client; record attempt; count consumption if dispatched.
8. Normalize / filter response; never persist raw bodies by default.
9. Write audit metadata (≥ 1 year retention policy).
10. Return standardized `UlipResult` to the caller.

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

Every **dispatched** business API attempt counts (success, no-data, provider error, retry). Local validation / authz / quota rejection does **not** count. Authentication login calls are tracked separately.

## 8. Extending with a new API

1. Register row in `ulip_apis` (or seeder) as Pending → Implemented.
2. Implement `UlipApiAdapter`.
3. Wire adapter in the registry service provider.
4. Add permissions / purposes / limits as needed.
5. Add Pest tests + (optional) Internal Admin search UI.
6. Staging verify; update catalogue status. Do **not** change gateway internals.
