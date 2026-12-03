# OwnFleet End-to-End Financial Reconciliation

**Audit Date:** 2026-12-03  
**Environments:** Legacy OwnFleet (`ownfleet_preview`, `:8001`) vs TruckBill Nexus (`nexus_qa_browser`, `:8002`)

## 1. Scenario `OF-01`: One Way Trip / Bilty -> Invoice -> Full Payment

| Metric                                 | Legacy (`TRIP-BR001-2026-0002` / `INV-BR001-2026-0001`) | Nexus (`Bilty 31` / `Invoice 2`)                                                                                                         | Variance   |
| -------------------------------------- | ------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------- | ---------- |
| **Agreed Freight**                     | `₹15,000.00` (`10 MT × ₹1,500`)                         | `₹15,000.00` (`10 MT × ₹1,500`)                                                                                                          | `₹0.00`    |
| **Diesel Expense**                     | `50.000 L × ₹90.00 = ₹4,500.00`                         | `50.000 L × ₹90.00 = ₹4,500.00`                                                                                                          | `₹0.00`    |
| **Toll / FASTag Expense**              | `₹350.00`                                               | `₹350.00`                                                                                                                                | `₹0.00`    |
| **Driver Allowance Expense**           | `₹500.00`                                               | `₹500.00`                                                                                                                                | `₹0.00`    |
| **Total Trip Expenses**                | `₹5,350.00`                                             | `₹5,350.00`                                                                                                                              | `₹0.00`    |
| **Net Trip Profit**                    | `₹9,650.00` (`64.3%`)                                   | `₹9,650.00` (`64.33%`)                                                                                                                   | `₹0.00`    |
| **Actual Distance (`10500 - 10000`)**  | `500 KM`                                                | `500.0 KM`                                                                                                                               | `0 KM`     |
| **Revenue / Expense / Profit per KM**  | `₹30.00 / ₹10.70 / ₹19.30`                              | `₹30.00 / ₹10.70 / ₹19.30`                                                                                                               | `₹0.00`    |
| **Driver Advance Settlement**          | Driver wallet (`Dr/Cr`)                                 | Advances `₹1,000.00` − Settled `₹500.00` − Recovered `₹500.00` = **`₹0.00`**                                                             | Reconciled |
| **Invoice Total**                      | `₹15,000.00`                                            | `₹15,000.00`                                                                                                                             | `₹0.00`    |
| **Partial Payment**                    | `₹5,000.00` (Balance `₹10,000.00`)                      | `₹5,000.00` (Receipt #2, Balance `₹10,000.00`)                                                                                           | `₹0.00`    |
| **Final Payment & Reversal (`OF-10`)** | `₹10,000.00` -> `Paid` (`₹0.00` balance)                | Receipt #3 `₹10,000.00` -> Reversed (`partial`, `₹10,000.00` balance) -> Re-paid Receipt #5 `₹10,000.00` -> **`Paid` (`₹0.00` balance)** | `₹0.00`    |

## 2. Scenario `OF-03`, `OF-06`, `OF-08`: Round Trip Consolidated Invoice + 2% TDS (Nexus)

- **Outward Bilty `32`**: `10 MT × ₹1,500 = ₹15,000.00`
- **Return Bilty `33`**: `8 MT × ₹1,200 = ₹9,600.00`
- **Consolidated Invoice `3`**: `₹24,600.00`
- **Receipt #4**: Cash `₹24,108.00` + Customer TDS (2%) `₹492.00` = **`₹24,600.00` settled**, Balance **`₹0.00`** (`Paid`).

## 3. Scenario `OF-04`, `OF-09`: Multi-Point + Inline Expense Edit (Nexus)

- **Pickup `P001` (`12 MT`) -> Drops `D001` (`7 MT`, `₹7,000.00`) + `D002` (`5 MT`, `₹10,000.00`)**: Total Freight `₹17,000.00`.
- **Inline Expense Edit (`OF-09`)**: Toll/FASTag `₹350.00` edited to `₹450.00`; Net Profit updated from `₹16,650.00` to `₹16,550.00` (`97.35%`).
