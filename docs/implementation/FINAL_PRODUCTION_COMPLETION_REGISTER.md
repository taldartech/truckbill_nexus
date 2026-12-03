# Final Production Completion Register

**Assignment start HEAD:** `56717bdc`  
**Remote baseline:** `98dafd51`  
**Last updated:** 2026-12-03  
**Authority:** Product Owner single-assignment final implementation & production certification

Statuses: `NOT STARTED` | `IN PROGRESS` | `IMPLEMENTED — VERIFICATION PENDING` | `VERIFIED` | `EXTERNAL BLOCKER` | `PRODUCT OWNER DECISION REQUIRED`

| ID      | Description                            | Status                             | Sources / notes                               | Commit     | Evidence                 |
| ------- | -------------------------------------- | ---------------------------------- | --------------------------------------------- | ---------- | ------------------------ |
| FPC-A01 | Owner subscription overview fields     | IN PROGRESS                        | `OwnerSubscriptionController`, `overview.tsx` | —          | —                        |
| FPC-A02 | Capacity (branch/seat/vehicle/credits) | IN PROGRESS                        | `CompanyCapacityService`                      | —          | —                        |
| FPC-A03 | Purchase / renewal / invoice actions   | IMPLEMENTED — VERIFICATION PENDING | Existing purchase/checkout                    | prior      | Phase3 tests             |
| FPC-A04 | Common renewal + prorate               | IMPLEMENTED — VERIFICATION PENDING | Purchase/lifecycle services                   | prior      | —                        |
| FPC-A05 | Entitlement refresh without re-login   | IMPLEMENTED — VERIFICATION PENDING | `PaymentEventProcessor` invalidate            | prior      | —                        |
| FPC-A06 | Owner session independence             | IN PROGRESS                        | Remove WorkspaceSession on checkout           | —          | —                        |
| FPC-A07 | Payment integrity / idempotency        | IMPLEMENTED — VERIFICATION PENDING | CheckoutVerificationService                   | prior      | Razorpay live = EXTERNAL |
| FPC-A08 | Browser Owner subscription journey     | NOT STARTED                        | Playwright / browser                          | —          | —                        |
| FPC-B01 | Route capability catalog completeness  | NOT STARTED                        | `subscription_route_capabilities.php`         | —          | —                        |
| FPC-B02 | SUB-01…SUB-15 HTTP authorization       | IN PROGRESS                        | Matrix + BrokerActivation tests               | `885b88f3` | Pest                     |
| FPC-B03 | Role × subscription matrix             | NOT STARTED                        | Owner/Admin/Operator/Viewer/NFV               | —          | —                        |
| FPC-C01 | Classify all 37 Legacy blades          | NOT STARTED                        | Legacy refs                                   | —          | Register                 |
| FPC-D01 | Broker exact print parity              | IN PROGRESS                        | LR Modern A/C partial                         | `0ed947bf` | —                        |
| FPC-E01 | OwnFleet exact print parity            | NOT STARTED                        | Driver settlement etc.                        | —          | —                        |
| FPC-F01 | Partload exact print parity            | NOT STARTED                        | Partload prints                               | —          | —                        |
| FPC-G01 | Template resolution all outputs        | IN PROGRESS                        | Entitlements done                             | `af8d82c5` | Pest                     |
| FPC-H01 | Production invoice presentation        | IMPLEMENTED — VERIFICATION PENDING | CustomerTaxInvoicePresentation                | `99f4179a` | Pest                     |
| FPC-I01 | Security / financial audit corrections | NOT STARTED                        | —                                             | —          | —                        |
| FPC-J01 | Browser operational journeys           | NOT STARTED                        | Playwright                                    | —          | —                        |
| FPC-K01 | PDF / visual evidence pack             | NOT STARTED                        | `storage` / docs evidence                     | —          | —                        |
| FPC-L01 | Production deployment runbook          | NOT STARTED                        | `PRODUCTION_DEPLOYMENT_RUNBOOK.md`            | —          | —                        |
| FPC-M01 | Full `composer ci:preflight` exit 0    | VERIFIED (baseline)                | Re-run after changes                          | `56717bdc` | local                    |
| FPC-M02 | MySQL focused certification            | NOT STARTED                        | Disposable MySQL                              | —          | —                        |

## External blockers (do not halt independent work)

| Blocker                                    | Affects           | Notes                                  |
| ------------------------------------------ | ----------------- | -------------------------------------- |
| Live Razorpay credentials / PO-P3-PAY-PROD | FPC-A07 live path | Sandbox/fake gateway remains for tests |
| GST e-Invoice / IRN provider               | FPC-H01 statutory | Do not fabricate IRNs                  |
| Remote GHA on unpushed HEAD                | CI green claim    | Local preflight only until PO push     |
