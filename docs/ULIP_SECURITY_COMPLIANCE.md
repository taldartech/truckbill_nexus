# ULIP Security, SOP Compliance & Testing

## Retained SOP controls

| Control                                | Mechanism                                                                |
| -------------------------------------- | ------------------------------------------------------------------------ |
| Login-based access                     | Environment-isolated cache token + distributed login lock                |
| Approved purposes                      | Catalogue `approved_purposes` + fail-closed `UlipAccessService`          |
| Secure credentials                     | Env secrets only; never logged                                           |
| ≥1 year transaction logs               | `ulip_api_requests` + `ulip:archive-audit-logs` (floor 365 days)         |
| Staging / production isolation         | `APP_ENV` → `UlipEnvironment`; separate deployment credentials           |
| Production authorization               | `ULIP_PRODUCTION_ENABLED`                                                |
| Production CRM MCA                     | `ULIP_MCA_CRM_PURPOSE_ENABLED`                                           |
| Customer GST / E-Way / SARATHI / Udyam | Config flags in `config/ulip.php`; default false until authorized        |
| Internal-only MCA                      | RBAC `INTERNAL_ULIP_*`                                                   |
| No silent mock in production           | Production `UlipService` always calls the live provider; tests fake HTTP |

## Must not log

Passwords, bearer tokens, complete response bodies, unnecessary PII.

## Testing

- Automated: `php artisan test --parallel tests/Feature/Ulip` and `php artisan test --parallel tests/Unit/Ulip` (faked HTTP).
- Browser QA: Internal MCA Search, Catalogue enable/disable, Logs filters (mock/local).
- Live staging / production: require evidence; never certify from mock alone.

## Removed (intentionally)

Advanced quotas, Redis business counters, Access & Limits UI, Usage dashboard, Settings/Staging Probe screens, configurable technical env knobs, separate API permission tables.
