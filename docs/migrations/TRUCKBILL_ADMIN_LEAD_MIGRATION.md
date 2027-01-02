# TruckBill Admin → Nexus CRM Lead Migration

**Status:** Mapping prepared from inspected schemas. Implementation lives in Nexus. The legacy application is not modified.  
**Source inspected:** `/Users/ttc/Sites/truckbill/_legacy_refs/truckbill_admin`  
**Destination:** TruckBill Nexus CRM (`crm_leads` and related tables)  
**Command:** `php artisan crm:migrate-legacy-leads`

This document records the actual field, status, and executive mappings before import. Production migration is a separate approved operation and is not executed by this change.

---

## 1. Source and destination

| Parameter      | Source                     | Destination                |
| -------------- | -------------------------- | -------------------------- |
| Application    | `truckbill_admin`          | `truckbill_nexus`          |
| Module         | Legacy CRM / Leads         | Nexus CRM / Leads          |
| Database       | Legacy database, read-only | Nexus database, read/write |
| Migration type | One-way, resumable extract | Import and reconciliation  |

The two applications do **not** share a database structure. Legacy leads use integer IDs. Nexus leads use UUIDs. Legacy follow-up state is a single `next_follow_up_at` date plus notes. Nexus has dedicated follow-up rows.

---

## 2. Source schema analysis

Inspected migrations and models:

- `leads` (`2026_06_17_033001`, city/state `2026_08_20`, follow-up date `2026_07_08`, trial status `2026_09_29`, soft deletes `2026_09_14`)
- `lead_notes`
- `users` (name, email; passwords are never read for import)
- Spatie `activity_log`
- `onboarding_invitations` (history only)

### 2.1 `leads`

| Column                                     | Type / notes                                                                                     |
| ------------------------------------------ | ------------------------------------------------------------------------------------------------ |
| `id`                                       | Integer primary key                                                                              |
| `name`                                     | Required contact name                                                                            |
| `company_name`                             | Nullable                                                                                         |
| `mobile`                                   | Nullable                                                                                         |
| `email`                                    | Required                                                                                         |
| `city`, `state`                            | Nullable free text, added later                                                                  |
| `product`                                  | `ownfleet`, `parchun`, `broker`, or null                                                         |
| `source`                                   | Free text, default `manual`                                                                      |
| `remarks`                                  | Nullable text                                                                                    |
| `status`                                   | `new`, `contacted`, `qualified`, `demo_scheduled`, `proposal_sent`, `trial`, `converted`, `lost` |
| `assigned_to`                              | Nullable FK to legacy `users.id`                                                                 |
| `utm_source`, `utm_medium`, `utm_campaign` | Nullable                                                                                         |
| `landing_url`, `referrer`, `ip_address`    | Nullable                                                                                         |
| `rejection_reason`                         | Nullable                                                                                         |
| `converted_at`                             | Nullable timestamp                                                                               |
| `next_follow_up_at`                        | Nullable date                                                                                    |
| `created_at`, `updated_at`                 | Timestamps                                                                                       |
| `deleted_at`                               | Soft delete                                                                                      |

Legacy leads do **not** store GSTIN, PAN, CIN, street address, PIN code, or an alternate mobile number.

### 2.2 Related source records

| Record                   | What exists                                                                                     |
| ------------------------ | ----------------------------------------------------------------------------------------------- |
| `lead_notes`             | `lead_id`, `user_id`, `body`, timestamps, `deleted_at`                                          |
| `activity_log`           | Spatie rows; lead events use `log_name = lead` and `subject_type = App\Models\Lead`             |
| `onboarding_invitations` | Product, company, email, mobile, expiry, used_at. Token hashes are secrets and are not imported |
| `users`                  | `id`, `name`, `email`. Used only to map executives                                              |

There is no dedicated follow-up outcome table and no separate ownership-history table. Ownership changes, where recorded, appear in `activity_log` properties.

### 2.3 Source values that are not destination enums

**Sources observed in legacy formatting:** `website_demo`, `website_contact`, `website_partner`, `website_other`, `fleetmores_com_demo`, `fleetmores_in_demo`, `fleetezee_com_demo`, `fleetezee_in_demo`, `manual`, plus any other free-text value.

**Products:** `ownfleet`, `parchun` (legacy Partload name), `broker`.

**Timezone:** legacy `config/app.php` timezone is `Asia/Kolkata`. Naive source timestamps are interpreted in `LEGACY_DB_TIMESTAMP_TIMEZONE` (default `Asia/Kolkata`) and stored in Nexus as UTC.

---

## 3. Destination schema analysis

Inspected Nexus tables and models:

- `crm_leads` including geography, campaign, nullable creator, CIN, and `interested_products`
- `crm_lead_follow_ups` — `assigned_to_user_id` and `created_by_user_id` are required
- `crm_lead_activities` — `activity_type`, `body`, `meta`; `sequence` is database-generated
- Soft deletes on leads and follow-ups; hard delete is forbidden

Nexus **does not** call `LeadService::create()` for this import. That path always creates status `New`, applies the 30-day duplicate window, and assigns the creating Internal user when no executive is selected. Manual CRM create does not send `LeadCapturedNotifier` mail.

### 3.1 Nexus lead statuses

`new`, `contacted`, `qualified`, `onboarding_invite_sent`, `onboarded`, `trial`, `converted`, `expired`, `disqualified`, `lost`

### 3.2 Nexus lead sources

`website`, `referral`, `cold_call`, `event`, `partner`, `ulip_mca`, `other`

### 3.3 Nexus interested products

`broker`, `ownfleet`, `partload`, `combined`, `undecided`

CRM lead city and state are stored as text. Master geography is not required.

---

## 4. Field mapping

Migrate only fields that exist on the source. Unsupported Nexus fields stay null. Unsupported source fields are preserved in remarks or activity history.

| Source                                                 | Destination                                                           | Rule                                                                                                                                          |
| ------------------------------------------------------ | --------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------- |
| `leads.id`                                             | `crm_legacy_lead_maps.legacy_lead_id` and `crm_leads.idempotency_key` | Permanent key `truckbill_admin:{id}`                                                                                                          |
| `leads.name`                                           | `crm_leads.contact_name`                                              | Required; blank fails validation                                                                                                              |
| `leads.email`                                          | `crm_leads.email`, `email_normalized`                                 | Lowercased for matching                                                                                                                       |
| `leads.mobile`                                         | `crm_leads.mobile`                                                    | Copied as stored; invalid historical mobiles are kept and reported                                                                            |
| `leads.company_name`                                   | `crm_leads.company_name`                                              | Copied                                                                                                                                        |
| GSTIN / PAN / CIN                                      | —                                                                     | Not present on source leads; not invented                                                                                                     |
| Address / PIN / alternate mobile                       | —                                                                     | Not present on source leads; not invented                                                                                                     |
| `leads.city`                                           | `crm_leads.city`                                                      | Text copy                                                                                                                                     |
| `leads.state`                                          | `crm_leads.state`                                                     | Text copy                                                                                                                                     |
| `leads.source`                                         | `crm_leads.source` + `source_channel`                                 | See source mapping                                                                                                                            |
| `leads.product`                                        | `interested_product` + `interested_products`                          | See product mapping                                                                                                                           |
| `leads.status`                                         | `crm_leads.status`                                                    | See status mapping; original status stored in activity meta                                                                                   |
| `leads.assigned_to`                                    | `crm_leads.assigned_to_user_id`                                       | See executive mapping                                                                                                                         |
| `leads.remarks`                                        | `crm_leads.remarks`                                                   | Copied                                                                                                                                        |
| `leads.rejection_reason`                               | Activity `legacy_rejection` and appended to remarks when present      | Preserved                                                                                                                                     |
| `leads.utm_*`, `landing_url`, `referrer`, `ip_address` | Same Nexus columns                                                    | Copied                                                                                                                                        |
| `leads.converted_at`                                   | `crm_leads.converted_at`                                              | Converted to UTC. `converted_company_id` stays null unless a later verified company link is approved                                          |
| `leads.next_follow_up_at`                              | `crm_lead_follow_ups.due_at`                                          | Date at start of day Asia/Kolkata. Closed leads (`lost`, `converted`) are imported as completed follow-ups so they do not reopen sales queues |
| `leads.created_at` / `updated_at`                      | Same Nexus timestamps                                                 | Asia/Kolkata → UTC                                                                                                                            |
| `leads.deleted_at`                                     | `crm_leads.deleted_at`                                                | Soft-deleted source rows stay deleted in Nexus                                                                                                |
| `lead_notes`                                           | `crm_lead_activities` type `note`                                     | Body preserved. Soft-deleted notes are recorded in activity meta and not restored as live notes                                               |
| `activity_log`                                         | `crm_lead_activities` type `legacy_activity`                          | Description, event, and safe properties preserved                                                                                             |
| `onboarding_invitations`                               | Activity `legacy_invitation`                                          | Id, product, email, used/expiry. **Never** copy `token_hash`                                                                                  |
| —                                                      | `created_by_user_id`                                                  | Configured existing internal actor. Users are not created                                                                                     |

---

## 5. Status mapping

Nexus already has a supported status for every imported lead. No new statuses are created.

| Legacy status    | Nexus status | Notes                                                                                  |
| ---------------- | ------------ | -------------------------------------------------------------------------------------- |
| `new`            | `new`        | Direct                                                                                 |
| `contacted`      | `contacted`  | Direct                                                                                 |
| `qualified`      | `qualified`  | Direct                                                                                 |
| `demo_scheduled` | `qualified`  | Nexus has no Demo Scheduled. Original status kept in activity meta                     |
| `proposal_sent`  | `qualified`  | Nexus has no Proposal Sent. Original status kept in activity meta                      |
| `trial`          | `trial`      | Status only. No trial, subscription, or invoice is created                             |
| `converted`      | `converted`  | Status and `converted_at` only. No company, trial, subscription, or invoice is created |
| `lost`           | `lost`       | Direct. `rejection_reason` preserved                                                   |
| empty / unknown  | —            | Lead is not imported. Recorded as `unmapped_status`                                    |

Requested labels that do **not** exist on the inspected source (`Follow-up`, `Interested`, `Demo Completed`, `Onboarded`, `Not Interested`, `Closed`) are not invented. If a live source later contains one of those values, it is treated as unknown and reported.

Nexus-only statuses (`onboarding_invite_sent`, `onboarded`, `expired`, `disqualified`) are not assigned by this importer.

---

## 6. Source and product mapping

| Legacy source                                         | Nexus `source` | `source_channel`                            |
| ----------------------------------------------------- | -------------- | ------------------------------------------- |
| `website`, `website_*`, `fleetmores_*`, `fleetezee_*` | `website`      | Original source value                       |
| `referral`                                            | `referral`     | Original                                    |
| `cold_call`                                           | `cold_call`    | Original                                    |
| `event`                                               | `event`        | Original                                    |
| `partner`, `website_partner`                          | `partner`      | Original                                    |
| `manual`                                              | `other`        | `manual`                                    |
| any other non-empty value                             | `other`        | Original value, reported as unmapped source |
| empty                                                 | `other`        | `manual`                                    |

| Legacy product    | Nexus product                                   |
| ----------------- | ----------------------------------------------- |
| `broker`          | `broker`                                        |
| `ownfleet`        | `ownfleet`                                      |
| `parchun`         | `partload`                                      |
| empty             | `undecided`                                     |
| unknown non-empty | `undecided`, original value preserved, reported |

---

## 7. Sales executive mapping

1. Optional explicit map in `config/crm_legacy_lead_migration.php`: legacy user id or legacy email → Nexus internal user email.
2. Otherwise match legacy `users.email` to an **active internal** Nexus user, case-insensitive.
3. If unmatched: keep original executive id/name/email in activity meta, leave the lead unassigned unless `LEGACY_CRM_MIGRATION_FALLBACK_ASSIGNEE_EMAIL` names an existing internal user, and report `unmapped_executive`.
4. Never copy passwords. Never create internal users.

Follow-ups require an assignee. If the lead has no mapped executive, the follow-up is assigned to the fallback user when configured, otherwise to the migration actor. The lead itself stays unassigned.

---

## 8. Duplicate handling

Permanent identity:

- Source application `truckbill_admin`
- Legacy lead id
- Stored in `crm_legacy_lead_maps` with unique `(source_application, legacy_lead_id)`
- Also written to `crm_leads.idempotency_key`

Re-running the importer skips mapped leads (`already_migrated`) and does not create a second row.

Potential matches against **existing Nexus leads** (including records that were not imported):

| Signal                                           | Handling                                            |
| ------------------------------------------------ | --------------------------------------------------- |
| Same normalized email                            | Ambiguous / review. Do not import. Do not overwrite |
| Same mobile **and** same normalized company name | Review. Do not import                               |
| GSTIN                                            | Source leads have no GSTIN; not used                |
| Mobile only, or company name only                | Weak match. Reported, lead is still imported        |

Existing Nexus rows are never updated by this pipeline.

---

## 9. Database configuration

There was no existing Nexus `legacy` connection. Add:

```
LEGACY_DB_CONNECTION=mysql
LEGACY_DB_HOST=127.0.0.1
LEGACY_DB_PORT=3306
LEGACY_DB_DATABASE=
LEGACY_DB_USERNAME=
LEGACY_DB_PASSWORD=
LEGACY_DB_TIMESTAMP_TIMEZONE=Asia/Kolkata
```

Use the actual legacy driver (`mysql`, `pgsql`, or `sqlite`). Credentials stay in the environment. The importer opens the connection read-only and never writes to it. Prefer a SELECT-only database user and a private network or approved SSH tunnel. Do not commit credentials or reports that contain customer data.

Required apply settings:

```
LEGACY_CRM_MIGRATION_ACTOR_EMAIL=
```

Optional:

```
LEGACY_CRM_MIGRATION_FALLBACK_ASSIGNEE_EMAIL=
LEGACY_CRM_MIGRATION_BATCH_SIZE=100
```

---

## 10. Migration architecture

The pipeline is an Artisan ETL inside Nexus. It does not modify `truckbill_admin`.

1. **Extract** — `LegacyLeadSourceReader` opens the `legacy` connection, sets the session read-only, and pages `leads` by stable integer id. Notes, Spatie activities, invitations, and assignee name/email are loaded per batch. Passwords and invitation token hashes are never selected for import.
2. **Transform and validate** — `LegacyLeadMapper` maps fields, statuses, sources, products, timestamps, and executives.
3. **Duplicate detection** — `LegacyLeadDuplicateFinder` checks the permanent source map, then Nexus email / mobile+company matches.
4. **Dry run** — default mode. No `crm_leads` writes.
5. **Import** — `LegacyLeadWriter` inserts the lead, history, follow-up, and map row in one Nexus transaction. `LeadService::create()` is not used, so capture mail, 30-day duplicate blocking, and trial sync do not run.
6. **Reconcile** — `--verify` checks every source lead has a map, the Nexus row exists, and soft-delete state matches.

Supporting records:

- `crm_legacy_lead_maps` — unique `(source_application, legacy_lead_id)`
- `crm_legacy_lead_migration_runs` — apply checkpoints
- Cache lock `crm:migrate-legacy-leads` — one execution at a time
- Reports under `storage/app/private/crm-legacy-lead-migrations/{run-id}/`

Required apply actor: an existing active internal Nexus user named by `LEGACY_CRM_MIGRATION_ACTOR_EMAIL`. The importer does not create users.

---

## 11. Execution commands

Default is a dry run:

```bash
php artisan crm:migrate-legacy-leads
php artisan crm:migrate-legacy-leads --dry-run
```

Write only with explicit apply. Interactive sessions ask for confirmation. Non-interactive runs also need `--force`:

```bash
php artisan crm:migrate-legacy-leads --apply
php artisan crm:migrate-legacy-leads --apply --force --limit=100
php artisan crm:migrate-legacy-leads --apply --force --resume
php artisan crm:migrate-legacy-leads --verify
```

`--resume` continues after the last apply checkpoint. A full apply without `--resume` starts at the first source id and still skips already mapped leads, which retries earlier validation failures.

`--verify` does not import missing rows.

---

## 12. Reports

Each execution writes:

- `summary.json` — totals, status counts, executive allocation, unmapped statuses/users, missing masters, follow-up/note/activity counts, elapsed time
- `exceptions.csv` — `legacy_lead_id`, `reason_code`, `reason`, `nexus_lead_id`

Console logs record `legacy_lead_id` and reason codes, not customer names, emails, or mobiles. Do not commit reports. The local disk root is already private storage.

Illustrative metrics only:

| Metric                                | Example |
| ------------------------------------- | ------- |
| Total legacy leads                    | 5,000   |
| Successfully migrated                 | 4,750   |
| Already migrated                      | 200     |
| Potential duplicates requiring review | 30      |
| Failed validation                     | 20      |

---

## 13. Backup and recovery

Before any production apply:

1. Take a verified Nexus database backup and confirm restore on a disposable copy.
2. Confirm the legacy connection is read-only.
3. Run dry-run and review `exceptions.csv`.
4. Apply a sample `--limit` batch and `--verify`.
5. Apply the full migration only after Product Owner approval.

If an apply is interrupted, re-run with `--apply --resume`. Already mapped leads are skipped. Do not delete Nexus CRM leads to "retry"; mapping plus idempotency keys prevent duplicates. Soft-deleted imported leads stay deleted.

This pipeline does not roll back by hard delete. Recovery is restore from the pre-migration backup.

---

## 14. Production migration checklist

- [ ] Legacy schema still matches this document, including `deleted_at` and `activity_log`
- [ ] `LEGACY_DB_*` points at a SELECT-only user over a private path or approved SSH tunnel
- [ ] `LEGACY_CRM_MIGRATION_ACTOR_EMAIL` is an existing active internal user
- [ ] Executive email map reviewed
- [ ] Nexus backup completed and restore-tested
- [ ] Dry-run report reviewed
- [ ] Sample batch applied and verified
- [ ] Product Owner approval recorded for full apply
- [ ] Full `--apply` executed
- [ ] `--verify` completed
- [ ] If legacy CRM stayed live, run a final incremental apply for new or previously failed ids
- [ ] Exception CSV stored securely, not in Git

Production execution is not part of this development change.

---

## 15. Reconciliation process

`--verify` accounts for every legacy lead id:

- mapped Nexus lead exists, including trashed rows
- source `deleted_at` matches Nexus soft-delete state
- unmapped source ids are mismatches

After apply, compare:

- source count vs mapped + already reviewed + failed
- follow-up and note counts in the summary
- converted/trial leads: status only, no new companies, trials, subscriptions, or invoices

---

## 16. Known limitations

- Source leads have no GSTIN, PAN, CIN, street address, PIN, or alternate mobile. Those Nexus fields stay empty.
- Nexus has no Demo Scheduled or Proposal Sent status. Those source values become `qualified`, with the original status kept in activity meta.
- Converted and trial source statuses do not create companies, trials, subscriptions, or invoices. Converted company links are left empty until a verified Nexus company association is approved.
- Follow-ups require an assignee. Unassigned imported leads still get a follow-up assigned to the fallback user or migration actor.
- City and state are free text. There is no legacy geography master id to resolve.
- Invitation token hashes are secrets and are not copied.
- Weak mobile-only or company-only matches are reported and still imported.
- Two source leads that share mobile and company name cause the later row to be held for review.
- `--resume` continues from the checkpoint and will not retry earlier failed ids; run apply without `--resume` to retry those.
- Live legacy databases were not queried during this implementation. Mapping is from inspected migrations and models. Confirm the production source schema before apply.
