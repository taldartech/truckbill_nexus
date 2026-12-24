# ULIP Developer Guide

All upstream ULIP API calling lives in **one production file**:

`app/Domains/Ulip/UlipService.php`

Read that file top to bottom: API definitions, public execution methods, authentication, HTTP, request/response handling, then security and error handling.

## Demonstration walkthrough

### Where the integration code resides

`UlipService` is the only class that logs in to ULIP, caches the bearer token, and posts to MCA_03, MCA_04, MCA_05, GST_01, EWAYBILL_01, SARATHI_01, SARATHI_02, TGSARATHI_01, UDYAM_01, ECHALLAN_01, VAHAN_04, VAHAN_05, and TGVAHAN_01. Controllers and CRM/GST/E-Way Bill/SARATHI/Udyam/E-Challan/VAHAN/TGVAHAN workflows call:

```php
$ulip->mca03($context, $cin);
$ulip->mca04($context, $cin);
$ulip->mca05($context, $din);
$ulip->gst01($context, $gstin);
$ulip->ewaybill01($context, $ewbNo);
$ulip->sarathi01($context, $dlNumber, $dob);
$ulip->sarathi02($context, $dlNumber);
$ulip->tgsarathi01($context, $dlNumber);
$ulip->udyam01($context, $udyamNo);
$ulip->echallan01($context, $vehicleNumber);
$ulip->vahan04($context, $vehicleNumber);
$ulip->vahan05($context, $chassisNumber, $engineNumber);
$ulip->tgvahan01($context, $vehicleNumber);
```

or the common method `execute($context, $apiCode, $input)`.

### How authentication works

1. TruckBill reads `ULIP_USERNAME` and `ULIP_PASSWORD` from the environment. Credentials are never stored in source.
2. A cached token is reused when present (`ulip:{environment}:token`).
3. Otherwise one process acquires a login lock and POSTs to `/ulip/v1.0.0/user/login` (or `ULIP_LOGIN_URL`).
4. The token is cached for 30 minutes, isolated by environment (`mock` / `staging` / `production`).
5. A provider `401` or `403` invalidates the token and retries the business call **once**.

### How APIs are called

1. `ULIP_ENABLED`, credentials, production gate, catalogue status, consumer type, RBAC, and approved purpose are checked.
2. The identifier (CIN, DIN, GSTIN, EWB number, driving licence number, Udyam number, vehicle number, or chassis and engine number) is normalized and validated.
3. An audit row is opened, dispatch is marked, and Laravel's HTTP client POSTs JSON with `Authorization: Bearer …`.
4. The response is mapped to a permitted payload. Sensitive MCA director fields are dropped.
5. The audit row is completed with status, HTTP code, duration, and a sanitized message.

### How credentials are managed

Secrets come only from environment variables listed in `docs/ULIP_DEPLOYMENT_GUIDE.md`. Do not hardcode usernames, passwords, or tokens. Audit rows must not contain passwords, bearer tokens, complete response bodies, or unnecessary personal data.

### How requests are authorized and logged

`UlipAccessService` enforces Internal Team MCA permissions, workspace GST, E-Way Bill, SARATHI, TGSARATHI, Udyam, E-Challan, VAHAN, and Telangana VAHAN permissions, catalogue `approved_purposes`, and production CRM/GST/E-Way Bill/SARATHI/Udyam/E-Challan/VAHAN/TGVAHAN gates. After Truck Create Fetch Details, the user can select available document types. Truck Create Fetch Details calls TGVAHAN/01 when the truck number starts with `TG` and VAHAN/04 for every other state registration. A separate Chassis and Engine Fetch Details button calls VAHAN/05 and then shows the same document-type checkboxes as Truck Number Fetch. `VahanVehicleDocumentRegistrar` re-looks up VAHAN/04, VAHAN/05, or TGVAHAN/01 from the fetch source used on Truck Create and registers only the selected types through `VehicleDocumentService`. Vehicle Documents fetch uses TGVAHAN/01 for a `TG` truck and VAHAN/04 otherwise, then reviews the mapped document fields before save. Changing Document Type after that fetch reapplies the mapped issue, effective, and expiry dates from the already fetched VAHAN suggestion. Every attempt is written to `ulip_api_requests`. Retention is at least one year (`ulip:archive-audit-logs`).

When `ULIP_ENABLED=false`, portal ULIP features are hidden and `UlipService` rejects execution before dispatch.

### How the AWS proxy works

ULIP sandbox traffic must leave from the whitelisted AWS instance IP. Local development tunnels that IP with SSH SOCKS5:

```bash
ssh -N -T -D 127.0.0.1:1080 \
  -o ExitOnForwardFailure=yes \
  -o ServerAliveInterval=30 \
  ubuntu@AWS_PUBLIC_IP
```

```env
ULIP_PROXY_URL=socks5h://127.0.0.1:1080
```

Authentication and every business ULIP request use that proxy. A failed proxy does **not** fall back to a direct connection. The proxy URL must stay on `127.0.0.1`.

### How new APIs can be added

Pending catalogue APIs stay non-executable. To add one later:

1. Add the code, path, and method to `UlipService::APIS`.
2. Add validation, payload, and response mapping methods in the same file, and route them from `validateApiInput()`, `buildApiPayload()`, and `parseApiResponse()`.
3. Add a dedicated public method such as `vahan04()`.
4. Update the catalogue seeder (`implementation_status=implemented`) and approved purposes.
5. Wire the calling controller or workflow to `UlipService`.
6. Add Pest coverage with `Http::fake()`.

Do not create a new HTTP client, token manager, gateway, or per-API adapter.

## Do not

- Add quota / commercial allowance tables.
- Add per-API permission tables for speculative future APIs.
- Store full ULIP response bodies or secrets in audit rows.
- Introduce runtime environment switches or force-mock flags.
- Enable production CRM MCA actions without `ULIP_MCA_CRM_PURPOSE_ENABLED`.
- Expose ULIP through external application API keys.

## Local verification

```bash
php artisan test --parallel tests/Feature/Ulip
php artisan test --parallel tests/Unit/Ulip
```

`php artisan test --parallel` accepts one path per invocation. Use automatic process detection; do not hardcode a process count.

Automated tests fake ULIP HTTP and do **not** require an SSH tunnel. Live sandbox verification needs authorized credentials and the whitelisted AWS connection — do not claim it from mock runs.

### Local sandbox via AWS SSH SOCKS proxy

When ULIP has whitelisted the AWS instance outbound IP (not your laptop), tunnel through that host:

```bash
# Start local SOCKS5 (bind loopback only)
ssh -i ~/.ssh/aws-key.pem -N -T \
    -D 127.0.0.1:1080 \
    -o ExitOnForwardFailure=yes \
    -o ServerAliveInterval=30 \
    -o ServerAliveCountMax=3 \
    ubuntu@AWS_PUBLIC_IP

# Verify egress IP matches the whitelisted address
curl --noproxy "" \
     --proxy socks5h://127.0.0.1:1080 \
     https://checkip.amazonaws.com

# Local .env (only ULIP uses this — not Razorpay/WhatsApp/etc.)
ULIP_PROXY_URL=socks5h://127.0.0.1:1080

php artisan config:clear
```

Stop the tunnel with Ctrl+C. Leave `ULIP_PROXY_URL` empty for direct connectivity (e.g. from the whitelisted host itself).

**Common errors**

| Symptom                                                   | Likely cause                                                      |
| --------------------------------------------------------- | ----------------------------------------------------------------- |
| “Unable to connect to ULIP through the configured proxy…” | SSH tunnel not running, wrong port, or tunnel died                |
| Invalid / non-local `ULIP_PROXY_URL`                      | Must be `socks5`/`socks5h` on `127.0.0.1` only                    |
| Auth / API errors after proxy works                       | Credentials, purpose gates, or ULIP provider response — not proxy |
