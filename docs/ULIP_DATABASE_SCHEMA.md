# ULIP Database Schema

## Core tables

| Table                     | Purpose                                           |
| ------------------------- | ------------------------------------------------- |
| `ulip_apis`               | Catalogue metadata, enablement, default limits    |
| `ulip_api_permissions`    | Scope permissions (`global` / `company` / `user`) |
| `ulip_api_limits`         | Scope daily/monthly limits                        |
| `ulip_api_requests`       | Sanitized transaction metadata                    |
| `ulip_api_usage_daily`    | Aggregated usage counters                         |
| `ulip_quota_reservations` | Concurrency / quota reservations                  |

## CRM extension

| Column | Table       | Notes                                                                            |
| ------ | ----------- | -------------------------------------------------------------------------------- |
| `cin`  | `crm_leads` | `varchar(21)`, index + partial unique on `lower(cin)` where `deleted_at IS NULL` |

Migration: `2026_12_16_185240_add_cin_to_crm_leads_table.php`

## Seeding

`UlipApiCatalogueSeeder` seeds catalogue rows for tests and local admin; no ULIP credentials in seed data.
