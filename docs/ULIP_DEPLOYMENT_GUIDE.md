# ULIP Deployment Guide (placeholders)

Configure via environment secrets only — never commit credentials.

| Variable                          | Purpose                                 |
| --------------------------------- | --------------------------------------- |
| `ULIP_ENABLED`                    | Master module switch                    |
| `ULIP_ENVIRONMENT`                | `mock` / `staging` / `production` label |
| `ULIP_PRODUCTION_ENABLED`         | Production dispatch gate                |
| `ULIP_FORCE_MOCK`                 | Force mock transport                    |
| `ULIP_BASE_URL`                   | Business API host                       |
| `ULIP_LOGIN_URL`                  | Optional login host override            |
| `ULIP_USERNAME` / `ULIP_PASSWORD` | Staging/production credentials          |
| `ULIP_MCA_CRM_PURPOSE_ENABLED`    | Production CRM MCA actions              |

## Checklist

1. Enable module and set environment label.
2. Provide credentials and India egress IP whitelist (staging/production).
3. Seed catalogue (`php artisan db:seed --class=UlipApiCatalogueSeeder`) in non-production setups.
4. Assign internal permissions (`internal.ulip.*`) via RBAC.
5. Enable `ULIP_MCA_CRM_PURPOSE_ENABLED` only after approved MCA CRM use-case documentation.
