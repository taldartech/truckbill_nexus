# Support Ticket Implementation

**Status:** Implemented (local)  
**Module:** Platform Support (`App\Domains\Support`) — distinct from legacy CRM `crm_support_tickets`.

## Surfaces

| Audience | Routes                                                                                   |
| -------- | ---------------------------------------------------------------------------------------- |
| Owner    | `/management/support`, create, detail                                                    |
| Branch   | `/support` (capability `platform.support`)                                               |
| Internal | `/admin/support/tickets`, assigned, create-on-behalf, categories, configuration, reports |

## Lifecycle

`open` → `in_progress` / `waiting_for_customer` → `resolved` → `closed`, with audited `reopened`.

Internal notes use `visibility=internal` and are excluded from customer Inertia props and customer message queries.

## Availability

Support is a platform capability and remains available during trial, active, grace, expired, and restricted operational access. Authentication and account security are not bypassed.

## CRM

Lead company workspace shows open/waiting counts, recent platform tickets, and create-on-behalf links. CRM dashboard ticket metrics use platform tickets and deep-link to `/admin/support/tickets/{id}`.

## Notifications

Outbox events: created, customer_reply, assigned, support_reply, resolved, closed, reopened. Ordinary platform support does not consume customer operational communication credits.

In-app operational notifications for support ticket created use `dispatchInAppAfterCommit`. Outbox rows are written inside the same database transaction as the ticket mutation and roll back with the mutation if it fails.

## SLA configuration (current behaviour)

| Setting / feature                                            | Status                                                                                                                                                                             |
| ------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `support_settings.sla_enabled`                               | **Honoured** — when `false`, new tickets do not receive `first_response_due_at`, `resolution_due_at`, or `sla_rule_id`.                                                            |
| Active `support_sla_rules` matched by ticket `priority`      | **Honoured** when `sla_enabled` is `true`.                                                                                                                                         |
| `support_settings.default_sla_rule_id`                       | **Not applied** to per-ticket due-date calculation (UI field only until a PO decision links defaults to ticket creation).                                                          |
| `waiting_for_customer` SLA clock pause                       | **Implemented** — `sla_paused_at` / `sla_waiting_seconds`; resume extends due dates once per pause via `support_ticket_sla_events`.                                                |
| Scheduled SLA breach detection / duplicate breach prevention | **Implemented** — `support:check-sla` every five minutes (`withoutOverlapping`); approaching / first-response / resolution overdue + escalate outbox events with idempotency keys. |
| `first_responded_at`                                         | **Honoured** — set on the first customer-visible Internal Team reply only (not internal notes, assignments, or hidden internal replies).                                           |

## Attachments

`support_ticket_attachments` are wired for Owner/Branch create + reply and Internal reply / private notes. Files are stored as platform-scoped support evidence (`PrivateFileService::storeSupportAttachment`) with SupportTicketAccess-authorized downloads. Internal-note attachments are excluded from customer Inertia props and customer download routes.
