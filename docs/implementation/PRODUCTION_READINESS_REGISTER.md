# Production Readiness Register

**Initial HEAD (this pass):** `98dafd51b5fd7aaf3a23395865a0fb2cd37e3287`  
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

| Requirement                              | Classification            | Notes                                              |
| ---------------------------------------- | ------------------------- | -------------------------------------------------- |
| Legacy inventory (`_legacy_refs/`)       | **Partially Implemented** | Paths verified; full template register **Missing** |
| Exact broker/ownfleet/partload formats   | **Missing**               | Stages 6–7 not started in this commit batch        |
| `LEGACY_PRINT_FORMAT_PARITY_REGISTER.md` | **Missing**               |                                                    |

## Engineering / CI

| Requirement                           | Classification          | Notes                                    |
| ------------------------------------- | ----------------------- | ---------------------------------------- |
| `composer ci:preflight` on final tree | **Pending**             | Re-run after substantive commits         |
| MySQL legacy parity (local)           | **External Dependency** | `nexus_user` access denied on test MySQL |

## Remaining genuine blockers (non-exhaustive)

1. Full subscription combination + URL/API certification.
2. Legacy print format implementation and side-by-side PDF evidence.
3. Statutory e-invoicing where legally required.
4. Production deployment credentials and integration certification (Razorpay live, etc.).
