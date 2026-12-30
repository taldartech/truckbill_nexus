# Local Demo Workspace Data Setup

**Authoritative local demo workspace seeder:** `Database\Seeders\LocalDemoWorkspaceSeeder`

`LocalDemoUserSeeder` has been **removed**. Do not add module-specific demo seeders (`CrmDemoSeeder`, `OwnFleetDemoSeeder`, etc.). Every authorized feature batch must extend this seeder with valid fixtures in the same delivery.

**Additional opt-in workflow demo seeder (Product Owner request):** `Database\Seeders\WorkflowDemoCompanySeeder`. This seeder is independent of the local demo workspace. It is never called by `DatabaseSeeder`.

**Command:**

```bash
LOCAL_DEMO_PASSWORD='your-local-secret' \
LOCAL_DEMO_PROFILE=standard \
php artisan db:seed --class=LocalDemoWorkspaceSeeder
```

**Safety:** Runs only in `local` or `testing`. Refuses production. **Never** called by `DatabaseSeeder`. Does not call Razorpay, send mail/SMS, or print passwords. Idempotent and deterministic.

---

## Prerequisites

1. PostgreSQL configured (see `.env.example`).
2. Migrations applied (`php artisan migrate`).
3. `LOCAL_DEMO_PASSWORD` set in the shell (or exported). Do not commit the value.
4. Optional `LOCAL_DEMO_PROFILE`: `small` | `standard` (default) | `large`.

---

## What is seeded

| Area         | Content                                                                                                                                                                        |
| ------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Foundations  | `RbacSeeder`, `SubscriptionCatalogueSeeder`                                                                                                                                    |
| Demo roles   | `demo.enquiry_manager`, `demo.enquiry_operator`, `demo.enquiry_viewer` (enquiry.* + platform ops; **no** delete / LR number adjust; **no** blanket grants on `customer.admin`) |
| Company A    | `Demo Logistics Alpha` — Mumbai HO + Pune Branch                                                                                                                               |
| Company B    | `Demo Freight Beta` — Ahmedabad HO + Surat Branch (tenant isolation)                                                                                                           |
| Users        | Owners, manager/operator/viewer/restricted (A), no-access user                                                                                                                 |
| Masters      | Parties (incl. customer/transporter), vehicles, bank/cash, owner stations/catalogues                                                                                           |
| Subscription | Trial (from company create) + draft contract where catalogue plans exist                                                                                                       |
| Enquiries    | Manual branch enquiries + website unassigned enquiry with durable external reference                                                                                           |

---

## Demo personas (emails)

Password = value of `LOCAL_DEMO_PASSWORD` (same for all demo users).

| Email                        | Purpose                                        |
| ---------------------------- | ---------------------------------------------- |
| `owner.alpha@demo.test`      | Company A Owner                                |
| `manager.alpha@demo.test`    | Branch manager with enquiry create/edit/assign |
| `operator.alpha@demo.test`   | Enquiry create/view                            |
| `viewer.alpha@demo.test`     | Enquiry view                                   |
| `restricted.alpha@demo.test` | Viewer–No Freight default role                 |
| `noaccess.demo@demo.test`    | Customer with no company membership            |
| `owner.beta@demo.test`       | Company B Owner                                |

---

## Idempotency

Re-running the seeder updates demo user passwords to the current `LOCAL_DEMO_PASSWORD` and skips creating duplicate companies, parties, catalogues, and enquiries (stable emails / fixture markers / external references).

---

## Example scenarios

1. Log in as `owner.alpha@demo.test` → Owner Panel → Branches / Users / Subscription.
2. Enter Mumbai HO → Masters → Parties / Vehicles.
3. Enquiry **API** (UI gated until `PO-P4-DESIGN-FORMAL`):

```bash
# After authenticating in browser/session, or via feature tests:
# GET/POST branch.enquiries.* JSON routes
```

4. Confirm Company B owner cannot see Company A parties/enquiries.
5. Website unassigned enquiry exists with `branch_id` null and an `enquiry_external_references` row.

---

## Deferred / excluded

- Phase 4 Enquiry **product UI** until design formal approval.
- Assignment, quotations, LR, conversion fixtures.
- `company_record` document UI.
- Production Razorpay charges, legally operative invoices, accounting postings.
- Document file binaries (upload via UI against masters when needed).

---

## Verification tests

```bash
php artisan test --compact tests/Feature/LocalDemoWorkspaceSeederTest.php
```

Covers production refusal, password requirement, isolation, idempotency, no mail/HTTP outbound, and no default-role enquiry blanket grants.

## Relation to default `DatabaseSeeder`

`DatabaseSeeder` seeds RBAC, geography, payment modes, GST rates, TDS rules, subscription catalogue, and the initial Internal Super Admin only. It never calls this demo seeder. Run demo seeding explicitly as shown above after `migrate --seed` when local demo personas are required.

---

## Workflow demo companies (opt-in)

Use this seeder when a demonstration needs three dedicated companies, each subscribed to one workflow.

```bash
LOCAL_DEMO_PASSWORD='your-local-secret' \
php artisan db:seed --class=WorkflowDemoCompanySeeder
```

**Safety:** Runs in `local` or `testing`. Other environments require `WORKFLOW_DEMO_SEED_ALLOWED=true`. Refuses production. Never called by `DatabaseSeeder`. Does not call Razorpay, ULIP, mail, SMS, or WhatsApp, and does not create subscription payment invoices. Operational demo documents are created through domain services. Idempotent: re-running does not duplicate companies, subscriptions, branches, masters, or marked demo transactions, and does not reset active subscription dates or an existing owner password. Manually created records outside the demo markers are left unchanged.

### Companies

| Company                 | Module   | Plan              | Add-ons                                                                                                                    | Tenure | Status |
| ----------------------- | -------- | ----------------- | -------------------------------------------------------------------------------------------------------------------------- | ------ | ------ |
| Demo Broker Logistics   | Broker   | Broker Business   | Lorry Hire/Voucher, Invoice, Accounting                                                                                    | Yearly | Active |
| Demo Partload Transport | Partload | Partload Business | Challan/Main Challan, Inward/DR, Accounting                                                                                | Yearly | Active |
| Demo OwnFleet Logistics | OwnFleet | OwnFleet Business | Advanced Expense, Vehicle Documents, Tyre, Battery, Vehicle Maintenance, Spare Parts/Store, Workshop/Job Cards, Accounting | Yearly | Active |

Each company stays on its own core workflow. An existing yearly Starter contract is upgraded in place to the Business plan and missing eligible add-ons, without changing the paid-through date. Each company has a complete profile, Head Office, GST configuration, two bank accounts and cash, current financial year, bilty numbering, default print template, accounting ledgers, and workflow masters. Paid Active subscriptions take precedence over any first-company trial, so trial expiry is not shown.

Operational fixtures use identifiable `workflow-demo:` markers and Asia/Kolkata dates across the previous 90 days, including today, the last 7 days, the current month, and the previous month. Broker, Partload, and OwnFleet transactions post through the same services used by the Branch Panel, so dashboards, outstanding reports, registers, trial balance, and financial statements read those postings. General Expenses are an OwnFleet capability, so they are seeded only for Demo OwnFleet Logistics. Partload collections are Delivery Receipt cash, bank, and due receipts plus customer invoice receipts; Partload has no Broker Voucher Payments menu. OwnFleet POD numbers are recorded on delivery; a POD file is attached only when one is uploaded.

### Demo account access

| Account                    | When it is used                                                                                      |
| -------------------------- | ---------------------------------------------------------------------------------------------------- |
| `owner.alpha@demo.test`    | Reused when the local demo workspace owner already exists. The seeder does not change that password. |
| `owner.workflow@demo.test` | Created only when `owner.alpha@demo.test` is absent. Password is the value of `LOCAL_DEMO_PASSWORD`. |

Log in as the owner, open Owner Panel, and switch among the three companies. Each company shows only its subscribed workflow plus the eligible add-on menus, common masters, accounting, reports, and settings.

### Verification tests

```bash
php artisan test --compact tests/Feature/WorkflowDemoCompanySeederTest.php
```
