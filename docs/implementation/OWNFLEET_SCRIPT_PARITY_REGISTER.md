# OwnFleet Script & Calculation Parity Register

**Audit Date:** 2026-12-03  
**Scope:** Client-side auto-calculations, validations, dynamic UI behaviors, and server-side business rules compared between Legacy OwnFleet and TruckBill Nexus.

| Script / Behavior | Legacy OwnFleet | TruckBill Nexus | Status |
|---|---|---|---|
| **Freight Auto-Calc (`Use Rate` ON)** | `Weight (Ton) × Rate (₹/Ton)` (`10 × 1500 = ₹15,000.00`), Freight input disabled | Identical (`10 × 1500 = ₹15,000.00`), Freight input disabled when `Use Rate` is ON | **MATCH** |
| **Load Type & Load Mix** | Auto-classified (`Empty` / `Half` / `Full`) | Auto-classified against truck capacity (`16 MT`: `0`=Empty, `8`=Partial/Half, `16`=Full) | **MATCH** |
| **Manual Expected Diesel Preservation** | Preserves user-entered `Expected Diesel (LTR)` when `Fuel Average` or `Distance` changes | Fixed in `ownfleet-step1-metrics-bar.tsx` (removed `planned_diesel_manually_set: false` reset on `Fuel Average` change) | **FIXED & MATCH** |
| **Expected vs Actual Performance** | `Expected Running = Expected Diesel × Mileage`; `Rate/KM = (Expected Diesel × Rate) ÷ Expected Running`; `Difference Amount = Unused KM × Rate/KM` when under, `₹0` when over | Exact formula parity verified (`100 × 4.5 = 450 KM`, `500 KM` actual -> `+50 KM`, `+11.11 LTR`, `₹20/KM`, `₹0` payable) | **MATCH** |
| **Start Meter < Truck Odometer Warning** | Inline warning shown when `Start Meter < Truck Running Meter` | Inline `odometerWarning` displayed in `ownfleet-step1-metrics-bar.tsx` | **MATCH** |
| **Loaded Stop Required Validation** | Blocks Save when loaded stop lacks Customer/Goods | Added `Goods Type *` validation in `lr-form.tsx` (One Way) and `ownfleet-trip.ts` (Round Trip) | **FIXED & MATCH** |
| **Expense Date Window Validation** | Validates against Trip business dates | `TripExpenseService::assertExpenseDateInTripWindow` validates in company timezone (`Asia/Kolkata` default) | **MATCH** |
| **Receive Payment Auto-Balance & TDS Quick-Fill** | Auto-fills remaining balance + `1%` / `2%` TDS + `Fill Net` | Added `key={invoice.balance_due}`, `Payment date` (`en-CA`), `1%` / `2%` TDS buttons, and `Fill Net` in `broker/invoices/show.tsx` | **FIXED & MATCH** |
| **Print Bilty Freight Toggle** | `With freight` / `Without freight` (default `Without freight`) | Added live `Without freight` / `With freight` toggle in `lorry-receipts/print.tsx` (defaults to `Without freight` for OwnFleet) | **FIXED & MATCH** |
