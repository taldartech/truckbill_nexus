# ULIP Architecture & Configuration

**Status:** Centralized integration (`UlipService`)  
**API calling code:** `app/Domains/Ulip/UlipService.php`

## Essential components

| Component                 | Responsibility                                                                  |
| ------------------------- | ------------------------------------------------------------------------------- |
| `UlipService`             | Authentication, token cache, HTTP, proxy, validation, parsing, retry, execution |
| `UlipAccessService`       | RBAC, catalogue purposes, production gates                                      |
| `UlipAuditService`        | Request logs and dispatch tracking                                              |
| `UlipFeatureAvailability` | `ULIP_ENABLED` visibility and backend block                                     |

Application modules call `UlipService::execute()` or the dedicated methods `mca03()`, `mca04()`, `mca05()`, `gst01()`, `ewaybill01()`, `sarathi01()`, `sarathi02()`, `tgsarathi01()`, `udyam01()`, `echallan01()`, `vahan04()`, `vahan05()`, `tgvahan01()`, `fastag01()`, `fastag02()`, and `toll01()`. CRM, GST, E-Way Bill, SARATHI/TGSARATHI, Udyam, E-Challan, VAHAN, and Telangana VAHAN workflows stay in `UlipLeadIntegrationService`, `GstinLookupService`, `EwaybillLookupService`, `SarathiLookupService`, `UdyamLookupService`, `EchallanLookupService`, `VahanLookupService`, `TgvahanLookupService`, and `VahanVehicleDocumentRegistrar`. Those lookup services map a successful provider result onto form fields or saved Truck Master records. They do not open a second ULIP HTTP client. Truck Master Fetch Details saves mapped E-Challan rows in `vehicle_echallans` and displays those saved pending/disposed records on the truck detail page. Truck Create Fetch Details fills mapped truck fields automatically and then lets the user select available document types. Truck Create Fetch Details calls TGVAHAN/01 when the truck number starts with `TG` and VAHAN/04 otherwise. A separate Chassis and Engine Fetch Details button calls VAHAN/05 and then shows the same document-type checkboxes as Truck Number Fetch. Selected types are registered as Vehicle Document rows after the truck is saved, using the same lookup source as the create-form fetch. Vehicle Documents fetch uses TGVAHAN/01 for a `TG` truck and VAHAN/04 otherwise, then reviews mapped document fields before save, and changing Document Type after a fetch reapplies the mapped dates for that type. The provider payload is not stored.

## Environment configuration

Preferred deployment secrets:

- `ULIP_BASE_URL`
- `ULIP_USERNAME`
- `ULIP_PASSWORD`

Also required for operational gates:

| Variable                       | Purpose                                                     |
| ------------------------------ | ----------------------------------------------------------- |
| `ULIP_ENABLED`                 | Master module switch                                        |
| `ULIP_PRODUCTION_ENABLED`      | Explicit production dispatch authorization (SOP)            |
| `ULIP_MCA_CRM_PURPOSE_ENABLED` | Production CRM MCA actions                                  |
| `ULIP_LOGIN_URL`               | Optional — only when auth host differs from `ULIP_BASE_URL` |
| `ULIP_PROXY_URL`               | Optional local SOCKS5 (`socks5h://127.0.0.1:1080`) via SSH  |

Staging vs production is derived from `APP_ENV` via `UlipEnvironment::fromApp()`. There is **no** runtime environment switch.

Technical defaults (not env-configurable): connect/request timeouts, token TTL (30 min), TLS verify, audit retention (≥365 days).

### Transport rules

- Automated tests fake ULIP HTTP responses. Production never silently falls back to mock data.
- Missing credentials return a clear unavailable / authentication-failed result.
- Optional `ULIP_PROXY_URL` applies only inside `UlipService` (auth + all APIs); empty = direct. Proxy failures do not fall back to a direct path.
- Only configured ULIP hosts and implemented endpoint paths can be requested.

## Request lifecycle

1. Module / credentials / production gate / catalogue / RBAC / purpose checks.
2. Input validation for the implemented API.
3. Persist audit attempt (`prepared`).
4. Resolve bearer token (reuse cache key `ulip:{environment}:token`; login lock for concurrent auth).
5. Mark `dispatch_initiated`, then HTTP POST.
6. Parse the API response; complete audit (`completed` / `dispatch_uncertain` / etc.).
7. On provider 401 or 403: invalidate token once and retry.

Timeouts after dispatch initiation are recorded as **uncertain** with `was_dispatched=true` (never as undispatched).

## Database (active)

- `ulip_apis` — catalogue (16 codes; enable/disable for implemented APIs)
- `ulip_api_requests` — transaction metadata (SOP retention ≥ 1 year)
- `vehicle_echallans` — saved mapped E-Challan rows per company truck

Dropped from active use (safe migration `2026_12_17_060000_*`): quota reservations, daily usage aggregates, API permission rows, API limit rows.

## Admin UI

Internal Team only:

1. MCA Search
2. API Catalogue
3. Request Logs

## Extending with a new API

See `docs/ULIP_DEVELOPER_GUIDE.md`.

FASTag and toll workflows use `VehicleFastagService` and the `App\Domains\OwnFleet\Toll` services. See `docs/ULIP_FASTAG_TOLL_INTEGRATION.md`.
