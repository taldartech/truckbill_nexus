# Product Owner Decision Register — Pre-Phase 11

**Date:** 13 December 2026  
**Rule:** Only genuine decisions. Independently implementable engineering defects are not listed here as “waiting on PO.”

| ID                 | Decision                                                            | Why PO must decide                  | Impact if deferred                                              | Recommended options                                                             |
| ------------------ | ------------------------------------------------------------------- | ----------------------------------- | --------------------------------------------------------------- | ------------------------------------------------------------------------------- |
| PO-DEC-PTL-ACCEPT  | Formal Partload operational acceptance of six reconstructed modules | Visual + workflow business sign-off | Phase 11 can still plan; Partload not formally closed           | Accept / Accept with exceptions / Reject with findings                          |
| PO-DEC-PTL-PRINT   | Visual acceptance of Partload print formats                         | Subjective layout parity            | Print remains engineering-complete                              | Accept / Request deltas                                                         |
| PO-DEC-AUD-CON-006 | Fine-grained trial/grace/restricted/suspended action cells          | Policy matrix incomplete            | Uniform mutation block remains                                  | Publish cell matrix or keep uniform rule as Accepted                            |
| PO-DEC-QR          | QR/Exchange Code entropy, TTL, rate limit, masking (`AUD-GAP-006`)  | Security parameters                 | QR/Exchange stays unimplemented                                 | Approve parameters then authorize build                                         |
| PO-DEC-PAY-PROD    | Live Razorpay merchant + Dashboard webhook evidence                 | External credentials/cost           | Paid live activation blocked                                    | Authorize test merchant first, then live                                        |
| PO-DEC-TAX         | Statutory GST/TDS filing + tax-invoice issuer validation            | Advisor                             | Local posting stays; production tax risk                        | Engage advisor                                                                  |
| PO-DEC-MV-FREIGHT  | Multi-vehicle enquiry hire: even split vs mandatory per-vehicle     | Commercial                          | Even-split default continues                                    | Option A even / Option B mandatory                                              |
| PO-DEC-ACC-ALLOC   | Manual Accounting voucher bill-wise beyond Broker invoices          | Product scope                       | Broker allocation works; OwnFleet/Partload manual alloc limited | Expand to unified invoices / Defer to Phase 11 reports era / Accept Broker-only |
| PO-DEC-P10-VAR     | Purchase-return variance ledger naming                              | Accounting presentation             | Stock Adjustment & Write-off used                               | Accept current / Rename                                                         |
| PO-DEC-EXT-COMMS   | Production Email/SMS/WhatsApp credentials                           | Cost + compliance                   | In-app only for mandatory alerts                                | Provision providers                                                             |
| PO-DEC-P11-AUTH    | Formal Phase 11 authorization                                       | Sequencing                          | Phase 11 must not start without this                            | Authorize after Pre-Phase 11 report                                             |

## Not PO decisions (engineering owns)

- FOC zeroing, challan occupancy cancel, challan decimal totals — **corrected** this pass.
- Mandatory in-app subscription alerts for grace/fail/restricted — **corrected** this pass.
- Draft Challan removal — already runtime Complete.
- Green CI #251 baseline preservation.
