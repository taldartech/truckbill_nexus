# ULIP API Catalogue

**Source:** Registered in `ulip_apis` via `UlipApiCatalogueSeeder`.  
**Rule:** Only APIs implemented in `UlipService` and operationally enabled can execute. Spec shapes for Future APIs are intentionally minimal until technical documents are reviewed.

| API Code     | Category   | Name                 | Implementation         | Staging verified | Production authorized | Operational  |
| ------------ | ---------- | -------------------- | ---------------------- | ---------------- | --------------------- | ------------ |
| ECHALLAN_01  | E-Challan  | E-Challan lookup     | Implemented (code)     | Pending live     | No                    | Configurable |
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
| TGVAHAN_01   | TGVAHAN    | TG VAHAN             | Implemented (code)     | Pending live     | No                    | Configurable |
| TOLL_01      | Toll       | Toll charges         | Pending Implementation | No               | No                    | Disabled     |
| UDYAM_01     | Udyam      | Udyam lookup         | Pending Implementation | No               | No                    | Disabled     |
| VAHAN_04     | VAHAN      | VAHAN vehicle lookup | Implemented (code)     | Pending live     | No                    | Configurable |
| VAHAN_05     | VAHAN      | VAHAN chassis lookup | Implemented (code)     | Pending live     | No                    | Configurable |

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

Truck Master Fetch Details is used on the vehicle detail page. A successful lookup saves mapped pending and disposed challans for that truck. Opening the truck detail page shows the saved records without another ULIP call. A later Fetch Details updates existing challans by challan number and inserts new ones. A failed lookup keeps the previously saved records.

Workspace users may call GST_01 and ECHALLAN_01 only when they can create or edit the company, branch, or party. VAHAN_04, VAHAN_05, and TGVAHAN_01 also allow Vehicle Document managers. MCA stays Internal Team only. Customer GST verification in production stays off (`ulip.gst_verification_purpose_enabled` is false in config, not an environment variable) until that use case is authorized. Customer E-Challan lookup in production stays off (`ulip.echallan_lookup_purpose_enabled` is false in config, not an environment variable) until that use case is authorized. Customer VAHAN lookup in production stays off (`ulip.vahan_lookup_purpose_enabled` is false in config, not an environment variable) until that use case is authorized. Customer Telangana VAHAN lookup in production stays off (`ulip.tgvahan_lookup_purpose_enabled` is false in config, not an environment variable) until that use case is authorized. The 2021 GST specification still needs a live sandbox check before production use. Re-run `UlipApiCatalogueSeeder` to refresh catalogue metadata in an existing database; it does not reset production authorization.

## ECHALLAN_01

|         |                                                                                       |
| ------- | ------------------------------------------------------------------------------------- |
| Method  | POST                                                                                  |
| Path    | `/ulip/v1.0.0/ECHALLAN/01`                                                            |
| Body    | `{ "vehicleNumber": "KL150000" }` — the key is camelCase                              |
| Service | `UlipService::echallan01()`                                                           |
| Lookup  | `EchallanLookupService` via `POST /echallan-lookup` (`vehicle_id` + `vehicle_number`) |

Source: ULIP Integration Requirement Document Version 4.0 (26/03/2026), section 1.3.1. Vehicle numbers must match `^[a-zA-Z0-9]{5,11}$` (trimmed and uppercased). Success data is in `response[0].response.data.Pending_data` and `Disposed_data`, using the official snake_case challan fields, including `name_of_violator`, `offence_details`, `rto_distric_name`, `dl_no`, and `court_address`. Nested `code: "305"` / `No Records Found!` is No Data. An outer `error: true` / `code: 400` body is treated as a provider rejection and keeps the provider message. Live sandbox verification is still required before production use.

## VAHAN_04

|         |                                                                                         |
| ------- | --------------------------------------------------------------------------------------- |
| Method  | POST                                                                                    |
| Path    | `/ulip/v1.0.0/VAHAN/04`                                                                 |
| Body    | `{ "vehiclenumber": "TN28AQ3165" }` — the key is lowercase                              |
| Service | `UlipService::vahan04()`                                                                |
| Lookup  | `VahanLookupService` via `POST /vahan-lookup` (`vehicle_number`, optional `vehicle_id`) |

Source: ULIP VAHAN Integration Requirement Document Version 7.0 (15/10/2026). Vehicle numbers must match `^[A-Z0-9]{5,11}$`. Truck Master Fetch Details maps only existing create-form fields: registration date, vehicle type, make, model, and manufacture year. Truck Create Fetch Details calls VAHAN/04 unless the truck number starts with `TG`, in which case it calls TGVAHAN/01. After Fetch Details, Truck Create shows checkboxes only for supported document types that have enough VAHAN data. Selecting a type previews the mapped values. After the Own truck is saved, only the selected RC, insurance, fitness, PUC, and road-tax records are registered through Vehicle Documents. A VAHAN or document-create failure keeps the truck. Vehicle Documents keeps the Own Vehicle selector and maps those same fields for review before save. If Document Type changes after that fetch, the form reapplies the mapped VAHAN dates for the newly selected type. VAHAN/04 supplies RC start dates from `rcRegnDt` and expiry dates for insurance, fitness, PUC, and road tax; it does not supply start dates for those expiry documents. Chassis, engine, unladen weight, addresses, financer, and other unused RC fields are not shown or stored. Nested `NO_DATA_FOUND` / `Vehicle Details not Found (code 231)` is No Data. Live staging can also return HTTP 200 with `responseStatus: SUCCESS` and inner `statusMessage: "Vehicle Details not Found"`; that is also No Data. If VAHAN/04 returns a Telangana XML RC payload, TruckBill maps those documented TG fields onto the same Truck Create fields. An outer `error: "true"` / `code: "400 BAD_REQUEST"` body keeps the provider message. Live sandbox verification is still required before production use.

## VAHAN_05

|         |                                                                                                                    |
| ------- | ------------------------------------------------------------------------------------------------------------------ |
| Method  | POST                                                                                                               |
| Path    | `/ulip/v1.0.0/VAHAN/05`                                                                                            |
| Body    | `{ "chasisnumber": "MBJTYKL1SPK188136", "enginenumber": "62242" }` — official keys, including the chassis spelling |
| Service | `UlipService::vahan05()`                                                                                           |
| Lookup  | `VahanLookupService` via `POST /vahan-chassis-lookup` (`chassis_number`, `engine_number`, optional `vehicle_id`)   |

Source: ULIP VAHAN Integration Requirement Document Version 7.0 (15/10/2026). Chassis numbers must match `^[^\s]{5,24}$`. Engine numbers must match `^[^\s]{1,30}$`; the official sample uses the last 5 digits. Truck Create keeps the Truck Number Fetch Details button unchanged. A separate Fetch Details button next to Chassis Number and Engine Number calls VAHAN/05 and fills the same mapped Truck Create fields as VAHAN/04. After that fetch, Truck Create shows the same Vehicle Document checkboxes used by Truck Number Fetch. Selected types are registered from VAHAN/05 after the Own truck is saved. If Truck Number is empty, the returned `rcRegnNo` fills it. Changing the truck number after a Truck Number Fetch clears previously fetched truck fields, including chassis and engine, so a later non-TG lookup cannot keep Telangana values. TGVAHAN/01 routing and mapping are unchanged. Nested `NO_DATA_FOUND` is No Data. An outer `error: "true"` / `code: "400 BAD_REQUEST"` body keeps the provider message. Customer production lookup stays gated with the existing VAHAN purpose flag. Live sandbox verification is still required before production use.

## TGVAHAN_01

|         |                                                                                             |
| ------- | ------------------------------------------------------------------------------------------- |
| Method  | POST                                                                                        |
| Path    | `/ulip/v1.0.0/TGVAHAN/01`                                                                   |
| Body    | `{ "vehiclenumber": "TG08T1024" }` — the key is lowercase                                   |
| Service | `UlipService::tgvahan01()`                                                                  |
| Lookup  | `TgvahanLookupService` via `POST /tgvahan-lookup` (`vehicle_number`, optional `vehicle_id`) |

Source: ULIP Telangana VAHAN Integration Requirement Document Version 2.0 (30/03/2026). Vehicle numbers must match `^[A-Z0-9]{5,11}$` and start with `TG`. Truck Create Fetch Details automatically calls TGVAHAN/01 when the truck number starts with `TG`, and VAHAN/04 for every other state registration. No separate Telangana checkbox is shown. Matching truck fields are filled automatically. Document-type checkboxes then appear for supported types that have enough RC data. Selected types are registered through Vehicle Documents after the Own truck is saved. Changing the truck number clears the pending fetch and previously fetched truck fields. Documented dates such as `Apr 23 2024 4:07PM` are converted to ISO dates for the form. Success data arrives as XML inside `response[0].response`, with `<isError>N</isError>`. HTTP 200 XML with `<isError>Y</isError>` / `No data found` is No Data. An outer `error: "true"` / `code: "400"` body keeps the provider message. Truck Create Fetch maps every official TGVAHAN field that has a matching Truck Create or Vehicle Document field: registration date, vehicle type, make, model, manufacture year, chassis number, and engine number, plus RC, insurance, fitness, PUC, road tax, and National Permit (`PERMIT_TYPE` `NP`) values. PUC `PUCCVALIDFROM` maps to issue and effective dates when present. `GVW` and `ULW` are not converted into Capacity (MT). Owner name, addresses, mobile number, and other fields with no matching UI control are not shown or stored. Live sandbox verification is still required before production use.
