# Partload Status Transition Matrix

**Baseline Nexus HEAD:** `dbee74d516a7a0d57a2d9ba82e3ceda28efd1b35`  
**Authority:** `App\Domains\Partload\*` services, `LorryReceiptService`, and enums — **not** frontend button visibility alone.  
**Legacy reference:** `/Users/ttc/Sites/truckbill/_legacy_refs/truckbill_partload`

## 1. Status vocabularies

| Document             | Status type                                            | Values                                                                   |
| -------------------- | ------------------------------------------------------ | ------------------------------------------------------------------------ |
| **Bilty**            | `App\Domains\Consignment\Enums\LrStatus`               | `Pending`, `InProgress`, `Delivered`, `Invoiced`, `Cancelled`            |
| **Challan**          | `App\Domains\Partload\Enums\PartloadChallanStatus`     | `Created`, `InProgress`, `Completed`, `Cancelled`                        |
| **Main Challan**     | `App\Domains\Partload\Enums\PartloadMainChallanStatus` | `Created`, `Dispatched`, `Cancelled`                                     |
| **Inward register**  | String on `PartloadInwardRegister.status`              | `received` (set on create) — **no PHP enum**                             |
| **Delivery Receipt** | String on `PartloadDeliveryReceipt.status`             | `posted` (set on create); soft-delete via `deleted_at` — **no PHP enum** |

Bilty also uses `delivered_at`, `cancelled_at`, and soft `deleted_at` (destroy) independent of enum labels.

## 2. Bilty (`LorryReceipt`, Partload context)

### 2.1 Meaning of `LrStatus` in Partload

| Status       | Operational meaning                                                                                           |
| ------------ | ------------------------------------------------------------------------------------------------------------- |
| `Pending`    | Booked at origin branch; not on an active challan line, or only eligible for loading / local DR.              |
| `InProgress` | On dispatched (or received) challan workflow, or restored after DR delete when dispatch/inward still applies. |
| `Delivered`  | Active `PartloadDeliveryReceipt` created (`PartloadDeliveryReceiptService::create`).                          |
| `Invoiced`   | On non-cancelled unified customer invoice line (`FtlInvoiceService::markInvoiced`).                           |
| `Cancelled`  | `LorryReceiptService::cancel` — terminal.                                                                     |

### 2.2 Bilty actions (domain)

| Action                            | Service                                     | Preconditions                                                           | Resulting Bilty status                           | Related documents                          | Financial impact                                        | Cancel / delete restrictions            |
| --------------------------------- | ------------------------------------------- | ----------------------------------------------------------------------- | ------------------------------------------------ | ------------------------------------------ | ------------------------------------------------------- | --------------------------------------- |
| **Create**                        | `LorryReceiptService::create`               | Partload entitlement; stations/parties/goods valid                      | `Pending`                                        | —                                          | Paid term → `postPartloadPaidBooking`                   | —                                       |
| **Update**                        | `LorryReceiptService::update`               | `Pending` only; not `Invoiced`                                          | `Pending`                                        | —                                          | Paid term financial delta → reverse/repost paid booking | —                                       |
| **Soft delete**                   | `LorryReceiptService::softDelete`           | `Pending` only; dependency guard empty                                  | Removed (`deleted_at`)                           | —                                          | Paid → `postPartloadPaidBookingCancelled`               | Remark required                         |
| **Cancel**                        | `LorryReceiptService::cancel`               | Not `Delivered`/`Invoiced`; `delivered_at` null; dependency guard empty | `Cancelled`                                      | —                                          | Reverse paid booking if any                             | Remark required; **see Pending gap** §7 |
| **Load on Challan**               | `PartloadChallanService::create` / `update` | Eligible Pending (origin branch) or Forward inward GRs                  | Unchanged until completion path                  | `Created` / open `PartloadChallan` + lines | Line freight snapshot on challan                        | —                                       |
| **Challan completion / dispatch** | `PartloadChallanService` completion path    | Open challan; lines present; Main membership rules apply                | `Pending` → `InProgress` for loaded LRs          | Challan progresses per service rules       | `postPartloadChallanDispatched` where applicable        | —                                       |
| **Challan cancel**                | `PartloadChallanService::cancel`            | Reverts eligible LRs when cancel rules allow                            | `InProgress` → `Pending` (subset)                | Challan `Cancelled`, lines soft-deleted    | Reverse challan dispatch ACC when needed                | —                                       |
| **Create DR**                     | `PartloadDeliveryReceiptService::create`    | Not delivered/invoiced/cancelled; no existing DR                        | `Delivered`                                      | `PartloadDeliveryReceipt`                  | `postPartloadDeliveryReceipt`                           | —                                       |
| **Delete DR**                     | `PartloadDeliveryReceiptService::delete`    | No active invoice on LR                                                 | `Delivered` → `InProgress` or `Pending`          | DR soft-deleted                            | Reverse DR posting                                      | Blocked if active `BrokerInvoiceLine`   |
| **Customer invoice**              | `FtlInvoiceService::create`                 | `FtlInvoiceEligibility` (TBB)                                           | → `Invoiced` (from Pending/InProgress/Delivered) | `BrokerInvoice`                            | Invoice accounting (shared FTL)                         | —                                       |
| **Invoice cancel / line remove**  | `FtlInvoiceService`                         | —                                                                       | Revert per `revertInvoicedStatuses`              | Invoice cancelled                          | Reversals per FTL rules                                 | —                                       |

### 2.3 Bilty transition diagram (simplified)

```mermaid
stateDiagram-v2
    direction LR
    Pending --> InProgress: Challan dispatched
    InProgress --> Pending: Challan cancelled (revert rules)
    Pending --> Delivered: Delivery Receipt
    InProgress --> Delivered: Delivery Receipt
    Delivered --> InProgress: DR deleted (if movement remains)
    Delivered --> Pending: DR deleted (no dispatch/inward)
    Pending --> Invoiced: TBB FTL invoice
    InProgress --> Invoiced: TBB FTL invoice
    Delivered --> Invoiced: TBB FTL invoice
    Invoiced --> Delivered: Invoice reverted and delivered_at set
    Invoiced --> InProgress: Invoice reverted, on dispatch
    Pending --> Cancelled: LR cancel
    InProgress --> Cancelled: LR cancel
```

## 3. Challan (`PartloadChallan`) — outgoing only

Outgoing Challans are **independent** of Inward Register. There is no parent FK from inward → challan and no `createFromChallan` / receive-challan path.

| Status       | Meaning                                                                                          |
| ------------ | ------------------------------------------------------------------------------------------------ |
| `Created`    | Saved load; editable until completed/cancelled; may attach to Main Challan.                      |
| `InProgress` | Linked on a Main Challan (membership) while Main remains open.                                   |
| `Completed`  | Operationally finished (dispatch / settlement path per service rules); LRs typically In Transit. |
| `Cancelled`  | Terminal; lines soft-deleted.                                                                    |

### 3.1 Challan actions

| Action     | Service method | Allowed from status   | Prohibited / conflicts                         | New status                          | Bilty impact        | Financial impact               | Cancel restrictions |
| ---------- | -------------- | --------------------- | ---------------------------------------------- | ----------------------------------- | ------------------- | ------------------------------ | ------------------- |
| **Create** | `create`       | —                     | Eligible booking LRs and/or Forward inward GRs | `Created` (or completed if flagged) | Lines created       | Dispatch path posts if applied | —                   |
| **Update** | `update`       | Open loading statuses | Not Completed/Cancelled                        | Same family                         | Replace lines       | On completion path             | —                   |
| **Cancel** | `cancel`       | Open / in-progress    | Blocked when forward-line dependencies require | `Cancelled`                         | Revert eligible LRs | Reverse dispatch ACC if needed | Remark required     |
| **Inward** | —              | —                     | **Removed** — inward is external-only          | —                                   | —                   | —                              | N/A                 |

## 4. Main Challan (`PartloadMainChallan`)

| Status       | Meaning                                                               |
| ------------ | --------------------------------------------------------------------- |
| `Created`    | Consolidates open child challans; editable membership.                |
| `Dispatched` | Dispatches each child via `PartloadChallanService::dispatchFromMain`. |
| `Cancelled`  | Detaches child challans (`partload_main_challan_id` cleared).         |

| Action              | Service                | From           | Prohibited                                         | To           | Child challan                   | Financial                                                        |
| ------------------- | ---------------------- | -------------- | -------------------------------------------------- | ------------ | ------------------------------- | ---------------------------------------------------------------- |
| **Create / update** | `create` / `update`    | —              | Children must be open loading, not on another main | `Created`    | Link `partload_main_challan_id` | —                                                                |
| **Dispatch**        | `dispatchWithinTenant` | `Created`      | Empty lines                                        | `Dispatched` | Each child completes dispatch   | `postPartloadMainChallanDispatched` + per-child challan dispatch |
| **Cancel**          | `cancel`               | `Created` only | **Not** `Dispatched`                               | `Cancelled`  | Unlink children                 | No dispatch reversal (never dispatched)                          |

Child challan on Main: **cannot** self-dispatch while linked (`partload_main_challan_id` set) unless dispatched from the Main.

## 5. Inward (`PartloadInwardRegister` / `PartloadInwardLine`) — incoming only

Typed external challan header (`challan_number` / `challan_date`). No `partload_challan_id` on the register. Forward GRs later attach to **outgoing** challan lines via `partload_challan_lines.partload_inward_line_id` only.

| Field              | Meaning                                               |
| ------------------ | ----------------------------------------------------- |
| Register `status`  | `received` when GR recorded.                          |
| Line `disposition` | `PartloadInwardDisposition::Delivery` or `::Forward`. |

| Action               | Service                                 | Entry conditions                                     | Result                       | Enables                                                      |
| -------------------- | --------------------------------------- | ---------------------------------------------------- | ---------------------------- | ------------------------------------------------------------ |
| **Create external**  | `PartloadInwardService::createExternal` | Typed challan no/date; Paid/To Pay lines; Agent role | Register + external GR lines | DR for `Delivery`; `Forward` → eligible for outgoing Challan |
| **Line disposition** | same                                    | To-station vs inward header to-station               | `Delivery` or `Forward`      | Pending delivery / forwarding pools                          |
| **Update / delete**  | `update` / `delete` (where implemented) | Guards for DR / forward challan usage                | Soft-delete / revised lines  | See reconstruction tests                                     |

## 6. Delivery Receipt (`PartloadDeliveryReceipt`)

| Action     | Service  | Preconditions                         | Result            | Bilty         | Financial                                 | Delete restrictions          |
| ---------- | -------- | ------------------------------------- | ----------------- | ------------- | ----------------------------------------- | ---------------------------- |
| **Create** | `create` | §4 in payment matrix                  | `status = posted` | `Delivered`   | `postPartloadDeliveryReceipt`             | Unique per LR                |
| **Update** | `update` | Open accounting period; `edit_remark` | Stays posted      | Unchanged     | Reverse/repost if financial fields change | —                            |
| **Delete** | `delete` | No active invoice on LR               | Soft delete       | Revert status | Reverse posting                           | `delete_remark`; period open |

Payment modes: `PartloadDeliveryPaymentMode` (`Cash`, `Bank`, `Due`).

## 7. Cross-document prohibitions (high-signal)

| Rule                                                      | Source                                   |
| --------------------------------------------------------- | ---------------------------------------- |
| Outgoing challan cancel blocked by occupied forward lines | `PartloadChallanService::cancel`         |
| Dispatched/completed main cancel rules                    | `PartloadMainChallanService::cancel`     |
| Only draft challan/main edit                              | `update` methods                         |
| DR delete blocked when active invoice                     | `PartloadDeliveryReceiptService::delete` |
| Invoiced bilty cannot edit                                | `LorryReceiptService::update`            |
| Delivered bilty cannot cancel                             | `LorryReceiptService::cancel`            |

## 8. UI vs domain note

Controllers expose URLs (e.g. `PartloadChallanController` cancel/edit when open; Main membership gates self-dispatch). **Authoritative behaviour is the service throws** (`PartloadConflictException`, `ValidationException`). Example: dispatch while on Main without main dispatch → `Challan is on a Main Challan; dispatch the Main Challan instead.`

`PartloadPrimaryOperationResolver` suggests next actions for UX; it does not gate mutations.

## 9. Pending / gaps

| Gap                                                        | Notes                                                                                                                                      |
| ---------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------ |
| Cancel Partload bilty while `InProgress` on active challan | No Partload entry in `CompositeLrDependencyGuard` — **Pending** product rule vs oversight.                                                 |
| Inward correction / cancellation                           | No domain service located — **Pending**.                                                                                                   |
| Partial DR / partial delivery                              | Quantities on inward lines support partial receive; **Pending** whether multiple DRs per bilty are intended (code enforces one DR per LR). |
| Historical electronic inward rows (pre-decouple)           | Migration backfills typed challan fields from parent challan; treat as **manual reconciliation candidates**, not proven external receipts. |

## 10. Related documents

- `PARTLOAD_PAYMENT_TERM_MATRIX.md`
- `PARTLOAD_OPERATIONAL_WORKFLOW.md`
- `PARTLOAD_LEGACY_RECONSTRUCTION_REGISTER.md`
