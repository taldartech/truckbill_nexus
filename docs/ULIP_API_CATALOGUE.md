# ULIP API Catalogue

**Source:** Registered in `ulip_apis` via `UlipApiCatalogueSeeder`.  
**Rule:** Only APIs implemented in `UlipService` and operationally enabled can execute. Spec shapes for Future APIs are intentionally minimal until technical documents are reviewed.

| API Code     | Category   | Name                 | Implementation         | Staging verified | Production authorized | Operational  |
| ------------ | ---------- | -------------------- | ---------------------- | ---------------- | --------------------- | ------------ |
| ECHALLAN_01  | E-Challan  | E-Challan lookup     | Pending Implementation | No               | No                    | Disabled     |
| EWAYBILL_01  | E-Way Bill | E-Way Bill lookup    | Pending Implementation | No               | No                    | Disabled     |
| FASTAG_01    | FASTag     | FASTag API 01        | Pending Implementation | No               | No                    | Disabled     |
| FASTAG_02    | FASTag     | FASTag API 02        | Pending Implementation | No               | No                    | Disabled     |
| GST_01       | GST        | GST lookup           | Implemented (code)     | Pending live     | No                    | Configurable |
| MCA_03       | MCA        | Company information  | Implemented (code)     | Pending live     | No                    | Configurable |
| MCA_04       | MCA        | Company directors    | Implemented (code)     | Pending live     | No                    | Configurable |
| MCA_05       | MCA        | Director information | Implemented (code)     | Pending live     | No                    | Configurable |
| SARATHI_01   | SARATHI    | SARATHI API 01       | Pending Implementation | No               | No                    | Disabled     |
| SARATHI_02   | SARATHI    | SARATHI API 02       | Pending Implementation | No               | No                    | Disabled     |
| TGSARATHI_01 | TGSARATHI  | TG SARATHI           | Pending Implementation | No               | No                    | Disabled     |
| TGVAHAN_01   | TGVAHAN    | TG VAHAN             | Pending Implementation | No               | No                    | Disabled     |
| TOLL_01      | Toll       | Toll charges         | Pending Implementation | No               | No                    | Disabled     |
| UDYAM_01     | Udyam      | Udyam lookup         | Pending Implementation | No               | No                    | Disabled     |
| VAHAN_04     | VAHAN      | VAHAN API 04         | Pending Implementation | No               | No                    | Disabled     |
| VAHAN_05     | VAHAN      | VAHAN API 05         | Pending Implementation | No               | No                    | Disabled     |

## MCA contracts (from ULIP MCA v4.0 — verify on staging)

| Code   | Method | Path                  | Input                                  | Notes                                     |
| ------ | ------ | --------------------- | -------------------------------------- | ----------------------------------------- |
| MCA_03 | POST   | `/ulip/v1.0.0/MCA/03` | CIN (21 chars, regex in `UlipService`) | Company + Balance Sheet rows in `data[]`  |
| MCA_04 | POST   | `/ulip/v1.0.0/MCA/04` | CIN                                    | Director list; sample includes duplicates |
| MCA_05 | POST   | `/ulip/v1.0.0/MCA/05` | DIN (8 digits, string)                 | Preserve leading zeros                    |

HTTP 200 with inner “No Data” → application `NO_DATA`, still counted as dispatched.

## GST_01

|         |                                                                    |
| ------- | ------------------------------------------------------------------ |
| Method  | POST                                                               |
| Path    | `/ulip/v1.0.0/GST/01`                                              |
| Body    | `{ "gstin": "15-character GSTIN" }` — the key is lowercase `gstin` |
| Service | `UlipService::gst01()`                                             |
| Lookup  | `GstinLookupService` via `POST /gstin-lookup`                      |

HTTP 200 with nested `responseStatus: ERROR` and `error: record_not_found` is No Data. A returned GSTIN that does not match the request is a failed lookup. Cancelled, suspended, and inactive registrations stay visible and are not treated as active.

The same Fetch Details control is used on company create, company settings, independent branch GST, and party create/edit (including quick create). Inherited branch GST does not call ULIP. Invoices, bilties, and print formats keep their saved snapshots.

Workspace users may call only GST_01, and only when they can create or edit the company, branch, or party. MCA stays Internal Team only. Customer GST verification in production stays off (`ulip.gst_verification_purpose_enabled` is false in config, not an environment variable) until that use case is authorized. The 2021 GST specification still needs a live sandbox check before production use. Re-run `UlipApiCatalogueSeeder` to refresh catalogue metadata in an existing database; it does not reset production authorization.
