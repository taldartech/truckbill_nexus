# Support Ticket Consolidation (CRM → Platform)

**Status:** Implemented (local)  
**CI context:** Regression recovery for `CrmSupportTicketTest` / dual-write mismatch (CI #212 Part G)

## Architecture decision

Platform Support (`App\Models\Support\SupportTicket`, `App\Domains\Support\SupportTicketService`) is the **only write path** for new tickets.

Legacy CRM surfaces (`admin.crm.tickets.*`, `App\Domains\Crm\SupportTicketService`) remain as a **compatibility façade**:

- HTTP routes and Inertia props stay on CRM URLs/components.
- Creates, assignments, and transitions write to `support_tickets` with `source = crm_compat`.
- CRM status vocabulary (`on_hold`, etc.) maps to platform statuses (`waiting_for_customer`, `reopened`).

Historical rows in `crm_support_tickets` are backfilled idempotently; legacy tables are **not** dropped.

## Lifecycle integrity (CI #212 Parts H–J)

- **Concurrency:** ticket mutations lock the `support_tickets` row (`lockForUpdate`), re-read status, then apply changes; outbox notifications dispatch via `DB::afterCommit`.
- **Unread (per side):** `customer_unread_since` bumps on customer-visible support replies; `internal_unread_since` bumps on customer replies. Customer show routes clear `customer_unread_since`; internal show clears `internal_unread_since` — reading one side does not clear the other.
- **Resolution history:** `support_ticket_resolution_events` retains each resolve/reopen cycle; reopen clears current ticket resolution fields without deleting events.

## Schema

### `support_tickets` extensions

| Column                 | Purpose                                                                |
| ---------------------- | ---------------------------------------------------------------------- |
| `company_id`           | Nullable — lead-only / internal CRM tickets do not fabricate companies |
| `crm_lead_id`          | Optional archival link to `crm_leads`                                  |
| `crm_legacy_ticket_id` | Unique idempotency key for migrated CRM rows                           |

### `crm_support_tickets` markers

| Column               | Purpose                                 |
| -------------------- | --------------------------------------- |
| `consolidated_at`    | Migration timestamp                     |
| `platform_ticket_id` | Points at authoritative platform ticket |

## Backfill

Migration `2026_12_08_030000_consolidate_crm_support_tickets_into_platform_support.php` runs `CrmSupportTicketBackfillService`:

- Preserves legacy UUID as platform ticket `id` when possible (CRM URLs keep working).
- Maps priority, status, assignee, due/resolution timestamps, description, resolution notes.
- Copies activities → `support_ticket_messages` / assignment events (attachments were not present on legacy CRM tickets).
- Safe to re-run: skips rows with `platform_ticket_id` or existing `crm_legacy_ticket_id`.

## Authorization

- CRM permissions gate CRM routes (`internal.crm.*`).
- CRM dashboard ticket metrics (`tickets_open`, `tickets_overdue`, `recent_tickets`) require `internal.support.view` (Super Admin included).
- CRM compat writes do **not** grant `internal.support.manage` / assign on the full Support console.

## Tests

- `tests/Feature/CrmSupportTicketTest.php` — HTTP create/assign, reopen rules, dashboard metrics, backfill idempotency, support-metrics permission gate.
- Run focused suite: `NEXUS_TEST_DB_PORT=5433 php artisan test --compact tests/Feature/CrmSupportTicketTest.php`

## Navigation

Admin CRM navigation no longer duplicates a separate Support Tickets entry. Ticket work lives under the platform **Support** workspace (`/admin/support/tickets*`). Legacy `admin.crm.tickets.*` routes remain as `crm_compat` façades for bookmarks and historical links.

## Remaining gaps

- CRM ticket index lists only `crm_compat` source tickets (not all platform tickets).
- Legacy `crm_support_tickets` table retained until PO verifies backfill in shared environments.
- Optional: redirect CRM ticket UI to `/admin/support/tickets/{id}` after PO design approval.
