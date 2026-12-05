# Phase 10 — Asset Lifecycle Register

This register records the authoritative state machines, physical identity invariants, and odometer/location rules for all Phase 10 OwnFleet assets.

---

## 1. Vehicle Operational Availability & Odometer Integrity (§8, §51, §126)

- **Own Vehicle Eligibility:** Asset fitments (tyres, batteries, preventive maintenance schedules, job cards) apply strictly to `VehicleOwnership::Own`. Market vehicles are blocked server-side from company-owned asset installations.
- **Operational Availability (`VehicleOperationalStatus`):**
    - `available` (default)
    - `under_maintenance` (blocking for new Trip allocation unless authorized audited exception)
    - `under_breakdown` (blocking for new Trip allocation unless authorized audited exception)
    - `awaiting_parts` (blocking for new Trip allocation unless authorized audited exception)
    - `returned_to_service` (selectable, normalized back to `available` on release)
- **Active Trip Non-Cancellation:** Recording a breakdown or maintenance event on a vehicle with an active `In Progress` Trip NEVER auto-cancels that Trip.
- **Odometer Progression (`vehicle_odometer_logs`):**
    - Every odometer entry (`trip_dispatch`, `trip_completion`, `maintenance`, `tyre_event`, `battery_event`, `inspection`, `manual_correction`, `meter_replacement`) is logged immutably.
    - Ordinary updates reject unjustified backward odometer movement (`new_odometer < current_odometer`).
    - Audited meter replacement (`meter_replacement`) or manual correction (`manual_correction`) requires mandatory remark and preserves cumulative asset km snapshots on prior fitments.

---

## 2. Vehicle Document Lifecycle (§15–§20)

- **States:** `valid` | `expiring_soon` | `expired` | `renewal_pending` | `superseded` (auto-derived from Company business date & configurable lead window; `superseded` set atomically when renewed).
- **Versioning:** Renewal preserves the prior `vehicle_documents` record (`superseded`) and creates `version + 1` linked via `supersedes_document_id`, recalculating reminder eligibility and preserving underlying `DocumentAttachment` / `StoredFile` objects.

---

## 3. Tyre Lifecycle State Machine (§21–§34, §123)

- **States:** `in_stock` | `installed` | `under_repair` | `under_retreading` | `warranty_claim` | `disposed` | `scrapped`.
- **Database Concurrency Invariants (PostgreSQL + MySQL 8.4):**
    - Active fitments (`removed_at IS NULL AND deleted_at IS NULL`) carry unique indexes on:
        1. `(tyre_id)` — prevents one physical tyre from active installation on multiple vehicles.
        2. `(vehicle_id, position_key)` — prevents one tyre layout position from holding multiple active tyres.
- **Operations:**
    - **Install:** `in_stock` -> `installed`, deducts store stock ledger (`asset_installation`), creates active `tyre_fitments`.
    - **Rotate:** Same vehicle atomic swap between two positions (or install into vacant position), closes prior fitment(s) at rotation odometer without resetting `cumulative_km`, opens new fitment(s).
    - **Remove:** Closes active fitment (`km_run = max(0, removal_odometer - install_odometer)`), updates `cumulative_km`, routes to `in_stock`, `under_repair`, `under_retreading`, `warranty_claim`, `scrapped`, or `disposed`.
    - **Replace:** Single DB transaction executing Removal of old tyre + Installation of new tyre on the same position.
    - **Inter-Vehicle Transfer:** Closes fitment on Source Vehicle, opens fitment on Destination Vehicle inside one transaction preserving `cumulative_km`.
    - **Retreading:** Preserves single physical tyre identity (`retread_count + 1`); never creates a duplicate tyre entity.
    - **Cost/km:** `(purchase_cost + cumulative_retread_cost + cumulative_repair_cost - disposal_recovery_amount) / cumulative_km`; returns `null` (displayed as `Unavailable`) when `cumulative_km <= 0`.

---

## 4. Battery Lifecycle State Machine (§35–§43)

- **States:** `in_stock` | `installed` | `under_charging` | `under_repair` | `warranty_claim` | `disposed` | `scrapped`.
- **Multi-Battery Support:** Vehicles define `battery_slot_count` (`>= 1`); slots `BAT-1..BAT-N` enforce unique active occupancy per `(vehicle_id, position_code)` and unique active `(battery_id)`.
- **Inspections & Warranty:** Periodic inspections record voltage, condition, charging status, recommended action, and next inspection date without fabricating arbitrary fault diagnosis. Warranty replacements preserve the old battery's removal history and link replacement identity cleanly.

---

## 5. Maintenance, Workshops & Job Cards (§44–§69)

- **Quick Maintenance & Detailed Job Card Convergence:** Both workflows persist an authoritative `VehicleMaintenance` record in the maintenance register, share the same stock ledger, asset lifecycle services, and accounting poster.
- **Job Card States:** `pending` → `in_progress` → `completed`, with optional `awaiting_parts`, `on_hold`, and `cancelled` (with mandatory remark and full stock/accounting reversal).
- **Mandatory Next Service Prompt:** Completion of Quick Maintenance or a Job Card includes optional-by-choice scheduling (`schedule_next_service`) calculating `next_due_date` (`completed_date + interval_days`) and/or `next_due_odometer_km` (`completed_odometer + interval_km`) per task schedule without overwriting unrelated schedules.

## Corrective pass (post CI #196)

- Job Card cancel restores only unused issued quantities; completed/financially finalized cards require authorized correction; asset operations need force + corrective note.
