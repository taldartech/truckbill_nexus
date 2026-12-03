# Production Readiness Register

**Initial HEAD (this pass):** `d1f3d5a5` (assignment baseline; register updated from on-disk evidence — no SHA claimed for uncommitted doc edits)  
**Assignment:** Subscription-driven architecture, legacy print parity, production audit (PO directive 2026-12-03)

Classification: **Implemented and Verified** | **Implemented but Unverified** | **Partially Implemented** | **Missing** | **External Dependency** | **Product Owner Decision Required**

## Customer tax invoices (operational)

| Requirement                                         | Classification                 | Notes                                                                                    |
| --------------------------------------------------- | ------------------------------ | ---------------------------------------------------------------------------------------- |
| Remove blanket SAMPLE disclaimer on issued invoices | **Implemented but Unverified** | `CustomerTaxInvoicePresentation`; conditional banners; browser/PDF certification pending |
| Draft / preview / cancelled markings                | **Implemented and Verified**   | Pest `CustomerTaxInvoicePresentationTest`                                                |
| Subscription tax invoice email                      | **Partially Implemented**      | `[SAMPLE]` removed for approved+configured; statutory e-invoice **External Dependency**  |
| e-Invoice / IRN                                     | **External Dependency**        | Pending statutory integration PO                                                         |

## Subscription entitlements

| Requirement                            | Classification                 | Notes                                                                                                                            |
| -------------------------------------- | ------------------------------ | -------------------------------------------------------------------------------------------------------------------------------- |
| Central capability resolver            | **Implemented and Verified**   | Pre-existing `CompanyCapabilityResolver`                                                                                         |
| Full route/screen matrix certification | **Partially Implemented**      | `SubscriptionCombinationMatrixTest` (SUB-01–11) + `BrokerActivationAndEntitlementMatrixTest` (SUB-12–15); browser matrix pending |
| Dynamic sidebar                        | **Implemented but Unverified** | `WorkspaceNavigationService` — combination testing pending                                                                       |

## Legacy print parity

| Requirement                              | Classification                 | Notes                                                                                                                                 |
| ---------------------------------------- | ------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------- |
| Legacy inventory (`_legacy_refs/`)       | **Implemented and Verified**   | 42 Blade files / 15 distinct formats — `LEGACY_PRINT_FORMAT_PARITY_REGISTER.md`                                                       |
| Nexus print render (15 formats)          | **Implemented but Unverified** | **15 / 15** preview + PDF on disk (`evidence/print-parity/CAPTURE_SUMMARY.json`); pixel/statutory parity vs Legacy **not** claimed   |
| Exact Legacy side-by-side PDF parity     | **Partially Implemented**      | Disposable Legacy apps reachable (login PNG on :8001/:8002/:8003); **no** matching Legacy PDFs for full seeded print transactions   |
| OwnFleet driver settlement print         | **Partially Implemented**      | Code present; outside 15-format capture inventory                                                                                     |
| `LEGACY_PRINT_FORMAT_PARITY_REGISTER.md` | **Implemented and Verified**   | Maintained with per-format Nexus paths and honest Legacy gap notes                                                                    |

## Engineering / CI

| Requirement                           | Classification          | Notes                                    |
| ------------------------------------- | ----------------------- | ---------------------------------------- |
| `composer ci:preflight` on final tree | **Pending**             | Re-run after substantive commits         |
| MySQL legacy parity (local)           | **External Dependency** | `nexus_user` access denied on test MySQL |

## Remaining genuine blockers (non-exhaustive)

1. Full subscription combination + URL/API certification.
2. Legacy **side-by-side** PDF evidence for the same seeded transactions (Nexus 15/15 capture complete; Legacy PDF export blocked/incomplete).
3. Statutory e-invoicing where legally required.
4. Production deployment credentials and integration certification (Razorpay live, etc.).
