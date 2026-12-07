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
