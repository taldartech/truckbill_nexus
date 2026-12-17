# ULIP Developer Guide — Adding an API

A new provider API should require **adapter + registration + validation/mapping + workflow integration + tests**. Do not change the gateway, authentication, or audit services for ordinary API work.

## Steps

1. **Adapter** — implement `UlipApiAdapter` under `app/Domains/Ulip/Adapters/…`
    - `validate()`, `buildPayload()`, `endpointPath()`, `parseResponse()`
2. **Register** — add the adapter class in `UlipServiceProvider` (and catalogue seeder entry if new code).
3. **Catalogue** — ensure `ulip_apis` has code, category, `implementation_status=implemented`, `approved_purposes`, `is_enabled` policy.
4. **Permissions** — reuse existing RBAC (`PermissionCodes::INTERNAL_ULIP_*`) or introduce a focused permission when a customer-facing API needs one.
5. **Workflow** — wire the calling controller/service to `UlipGateway::execute()` with an approved purpose.
6. **Tests** — feature coverage for success, no-data, validation reject, purpose deny, disabled API; use testing mock transport or an explicit fake binding.

## Do not

- Add quota / commercial allowance tables.
- Add per-API permission tables for speculative future APIs.
- Store full ULIP response bodies or secrets in audit rows.
- Introduce runtime environment switches or force-mock flags.
- Enable production CRM MCA actions without `ULIP_MCA_CRM_PURPOSE_ENABLED`.

## Local verification

```bash
php artisan test --compact tests/Feature/Ulip tests/Unit/Ulip
```

Automated tests bind `MockUlipTransport` and do **not** require an SSH tunnel.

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

Staging/live verification requires real credentials and approved IP allowlisting — do not claim it from mock runs.
