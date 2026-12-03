# Final Production Completion Register

**Assignment start HEAD:** `d1f3d5a5`  
**Authority:** Product Owner single-assignment final implementation & production certification  
**Last updated:** 2026-12-03

Statuses: `NOT STARTED` | `IN PROGRESS` | `IMPLEMENTED — VERIFICATION PENDING` | `VERIFIED` | `EXTERNAL BLOCKER` | `PRODUCT OWNER DECISION REQUIRED`

| ID      | Description                          | Status                             | Commit           | Evidence                      |
| ------- | ------------------------------------ | ---------------------------------- | ---------------- | ----------------------------- |
| FPC-A01 | Owner subscription overview fields   | IMPLEMENTED — VERIFICATION PENDING | `7479dcfd`       | Pest overview completeness    |
| FPC-A02 | Capacity branch/seat/vehicle/credits | IMPLEMENTED — VERIFICATION PENDING | `7479dcfd`       | Pest                          |
| FPC-A03 | Purchase / renewal / invoice actions | VERIFIED                           | prior            | Phase3 / Billing              |
| FPC-A04 | Common renewal + prorate             | VERIFIED                           | prior            | Phase3                        |
| FPC-A05 | Entitlement refresh without re-login | VERIFIED                           | prior            | PaymentEventProcessor         |
| FPC-A06 | Owner session independence           | IMPLEMENTED — VERIFICATION PENDING | `7479dcfd`       | Pest session null             |
| FPC-A07 | Payment integrity                    | IMPLEMENTED — VERIFICATION PENDING | prior            | Live Razorpay EXTERNAL        |
| FPC-A08 | Browser Owner subscription journey   | IN PROGRESS                        | —                | Playwright chromium install   |
| FPC-B01 | Route capability catalog             | IMPLEMENTED — VERIFICATION PENDING | `ba0f0ad3`       | Pest                          |
| FPC-B02 | SUB-01…SUB-15 HTTP                   | IMPLEMENTED — VERIFICATION PENDING | `ba0f0ad3`+prior | Pest HTTP + BrokerActivation  |
| FPC-B03 | Role × subscription                  | IMPLEMENTED — VERIFICATION PENDING | prior            | BrokerActivation viewer       |
| FPC-C01 | Classify Legacy blades               | VERIFIED                           | `63086564`       | 42 files / 15 distinct        |
| FPC-D01 | Broker print parity                  | IMPLEMENTED — VERIFICATION PENDING | `63086564`       | Nexus 9/9 PDFs under `evidence/print-parity/broker/`; Legacy side-by-side pending |
| FPC-E01 | OwnFleet settlement print            | IMPLEMENTED — VERIFICATION PENDING | `63086564`       | Not in 15-format capture; Legacy login PNG only |
| FPC-F01 | Partload print parity                | IMPLEMENTED — VERIFICATION PENDING | `70e8188f`       | Nexus 6/6 PDFs under `evidence/print-parity/partload/`; Legacy side-by-side pending |
| FPC-G01 | Template resolution                  | IMPLEMENTED — VERIFICATION PENDING | `af8d82c5`+      | Pest                          |
| FPC-H01 | Production invoice presentation      | IMPLEMENTED — VERIFICATION PENDING | `99f4179a`       | Pest                          |
| FPC-I01 | Security / financial corrections     | IN PROGRESS                        | —                | Focused financial suites      |
| FPC-J01 | Browser operational journeys         | IN PROGRESS                        | —                | Broker E2E specs exist (`tests/e2e/broker/*`); print parity captured separately — full journey certification not claimed |
| FPC-K01 | PDF / visual evidence                | IN PROGRESS                        | `63086564`       | **15 / 15** Nexus print PDFs + previews (`CAPTURE_SUMMARY.json`); Legacy PDF pairs **0**; Owner browser PNG under `evidence/browser/` |
| FPC-L01 | Production deployment runbook        | VERIFIED                           | `e4bd0b8f`       | Doc                           |
| FPC-M01 | Full ci:preflight exit 0             | VERIFIED                           | `1ba271e8`       | Local exit 0                  |
| FPC-M02 | MySQL focused certification          | EXTERNAL BLOCKER                   | —                | Access denied nexus_user@3307 |

## External blockers

| Blocker                        | Affects           |
| ------------------------------ | ----------------- |
| Live Razorpay / PO-P3-PAY-PROD | FPC-A07 live path |
| GST e-Invoice / IRN            | FPC-H01 statutory |
| Remote GHA until PO push       | CI green claim    |
| Legacy DejaVu vs browser fonts | Pixel PDF parity  |
| MySQL `nexus_user` from host   | FPC-M02           |

## Print inventory

- Inventoried Blade files: **42**
- Distinct applicable formats: **15**
- Code-implemented Legacy layouts: Modern A/C, Partload `legacy_partload` shell, Driver settlement shell
- Nexus browser/PDF verified formats: **15 / 15** (`docs/implementation/evidence/print-parity/`, `CAPTURE_SUMMARY.json` all `ok: true`)
- Legacy side-by-side verified formats: **0** (login reachability only on disposable Docker :8001–:8003)
- Owner overview browser capture: `evidence/browser/` (separate from print parity set)
