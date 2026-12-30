# ULIP API Catalogue

**Source:** Registered in `ulip_apis` via `UlipApiCatalogueSeeder`.  
**Rule:** Only APIs implemented in `UlipService` and operationally enabled can execute. Spec shapes for Future APIs are intentionally minimal until technical documents are reviewed.

| API Code     | Category   | Name                  | Implementation     | Staging verified | Production authorized | Operational  |
| ------------ | ---------- | --------------------- | ------------------ | ---------------- | --------------------- | ------------ |
| ECHALLAN_01  | E-Challan  | E-Challan lookup      | Implemented (code) | Pending live     | No                    | Configurable |
| EWAYBILL_01  | E-Way Bill | E-Way Bill lookup     | Implemented (code) | Pending live     | No                    | Configurable |
| FASTAG_01    | FASTag     | FASTag toll crossings | Implemented (code) | Pending live     | No                    | Configurable |
| FASTAG_02    | FASTag     | FASTag details        | Implemented (code) | Pending live     | No                    | Configurable |
| GST_01       | GST        | GST lookup            | Implemented (code) | Pending live     | No                    | Configurable |
| MCA_03       | MCA        | Company information   | Implemented (code) | Pending live     | No                    | Configurable |
| MCA_04       | MCA        | Company directors     | Implemented (code) | Pending live     | No                    | Configurable |
| MCA_05       | MCA        | Director information  | Implemented (code) | Pending live     | No                    | Configurable |
| SARATHI_01   | SARATHI    | SARATHI API 01        | Implemented (code) | Pending live     | No                    | Configurable |
| SARATHI_02   | SARATHI    | SARATHI API 02        | Implemented (code) | Pending live     | No                    | Configurable |
| TGSARATHI_01 | TGSARATHI  | TG SARATHI            | Implemented (code) | Pending live     | No                    | Configurable |
| TGVAHAN_01   | TGVAHAN    | TG VAHAN              | Implemented (code) | Pending live     | No                    | Configurable |
| TOLL_01      | Toll       | Toll charges          | Implemented (code) | Pending live     | No                    | Configurable |
| UDYAM_01     | Udyam      | Udyam lookup          | Implemented (code) | Pending live     | No                    | Configurable |
| VAHAN_04     | VAHAN      | VAHAN vehicle lookup  | Implemented (code) | Pending live     | No                    | Configurable |
| VAHAN_05     | VAHAN      | VAHAN chassis lookup  | Implemented (code) | Pending live     | No                    | Configurable |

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

Workspace users may call GST_01 when they can create or edit the company, branch, or party, EWAYBILL_01 when they can create or edit the branch, and UDYAM_01 when they can create or edit a company or party. MCA stays Internal Team only. Customer GST verification in production stays off (`ulip.gst_verification_purpose_enabled` is false in config, not an environment variable) until that use case is authorized. The 2021 GST specification still needs a live sandbox check before production use. Re-run `UlipApiCatalogueSeeder` to refresh catalogue metadata in an existing database; it does not reset production authorization.

## EWAYBILL_01

|         |                                                           |
| ------- | --------------------------------------------------------- |
| Method  | POST                                                      |
| Path    | `/ulip/v1.0.0/EWAYBILL/01`                                |
| Body    | `{ "ewbNo": "12-digit EWB number" }` — format `[0-9]{12}` |
| Service | `UlipService::ewaybill01()`                               |
| Lookup  | `EwaybillLookupService` via `POST /ewaybill-lookup`       |

HTTP 200 with nested `responseStatus: ERROR` and `errorCodes: "404"` is No Data. A returned `ewbNo` that does not match the request is a failed lookup. Documented vehicle rows are read from `VehiclListDetails`.

The lookup endpoint still returns the full normalized bill, including status, PIN codes, HSN, and vehicles. Spaces in the entered E-Way Bill number are stripped before validation. Dates are applied only when the returned bill is active (`ACT`) and the valid-upto date is not in the past. A cancelled, discarded, or expired bill stays visible with its status, and the form dates are left unchanged. An applicable lookup fills Date and Valid until on Bilty / Partload rows, and Expiry on OwnFleet legs and multi-point allocations, and does not show a result row after those dates are applied. The button then reads Applied, stays green, and stays disabled until the E-Way Bill number or an applied date changes. If a date cannot be applied, a compact row shows the bill number, status, bill date, valid upto, HSN, and PIN codes.

Workspace users may call EWAYBILL_01 when they can create or edit the branch. Internal Team with `INTERNAL_ULIP_MANAGE` can still execute the gateway. Customer E-Way Bill lookup in production stays off (`ulip.ewaybill_lookup_purpose_enabled` is false in config, not an environment variable) until that use case is authorized. The ULIP EWAYBILL v3.0 specification still needs a live sandbox check before production use. Re-run `UlipApiCatalogueSeeder` to refresh catalogue metadata in an existing database; it does not reset production authorization.

## SARATHI_01 and SARATHI_02

|         |                                                                                        |
| ------- | -------------------------------------------------------------------------------------- |
| Method  | POST                                                                                   |
| Path    | `/ulip/v1.0.0/SARATHI/01` and `/ulip/v1.0.0/SARATHI/02`                                |
| Body    | SARATHI/02 `{ "dlnumber": "UP9620110001440" }`. SARATHI/01 adds `"dob": "YYYY-MM-DD"`. |
| Service | `UlipService::sarathi01()` and `UlipService::sarathi02()`                              |
| Lookup  | `SarathiLookupService` via `POST /sarathi-lookup`                                      |

Driver Master create and edit, and Party create or edit with the Driver role selected, show a compact Driving licence section above Basic information. Verification defaults to SARATHI/02 (DL number only). Date of birth appears only when the operator chooses SARATHI/01. A successful lookup previews holder name, licence status, transport and non-transport validity, and vehicle classes. Confirming applies the name, licence number, and the later validity date to the existing driver fields. Manual entry stays available, and the licence number is not repeated in Driver details while verification is shown.

SARATHI/02 and the matching browser check accept a compact licence of 8–25 letters or digits that contains at least one letter. SARATHI/01 date of birth must be a real calendar date in `YYYY-MM-DD`. If SARATHI/02 returns a licence number, that number must match the request. HTTP 200 with the documented not-found envelopes is No Data. SARATHI/01 returns only holder, licence, status, validity, and class fields; biometric identifiers, photos, and addresses are dropped. The same Driving licence section is shown on Driver Master create/edit, Party create/edit with the Driver role, and party quick-create. Workspace users may call SARATHI when they can create or edit the branch. Internal Team with `INTERNAL_ULIP_MANAGE` can still execute the gateway. Customer driving-licence verification in production stays off (`ulip.sarathi_verification_purpose_enabled` is false in config, not an environment variable) until that use case is authorized. The ULIP SARATHI v5.0 specification still needs a live sandbox check before production use. The SARATHI/01 success body is not fully printed in that PDF; the adapter reads the documented `dldetobj` keys (`dlobj`, `bioObj`, `dlcovs`). Re-run `UlipApiCatalogueSeeder` to refresh catalogue metadata in an existing database; it does not reset production authorization.

## TGSARATHI_01

|         |                                                                                                 |
| ------- | ----------------------------------------------------------------------------------------------- |
| Method  | POST                                                                                            |
| Path    | `/ulip/v1.0.0/TGSARATHI/01`                                                                     |
| Body    | `{ "dlnumber": "AP01120130018301" }` — compact 8–25 letters or digits, with at least one letter |
| Service | `UlipService::tgsarathi01()`                                                                    |
| Lookup  | `SarathiLookupService` via `POST /sarathi-lookup` with `"telangana": true`                      |

The same Driving licence section used for SARATHI shows **Verify with date of birth** and **Telangana Licence** on one row. Selecting Telangana disables the date-of-birth option and calls TGSARATHI/01 with the licence number already entered. ULIP returns JSON whose inner `response` is XML (`NewDataSet`). `isError=Y` or `No data found` is No Data. An empty `DLNumber` without that not-found envelope is an incomplete response, not No Data. Masked personal values (`*`, `X`) are dropped. Unmasked licence number, address, mobile, state, status, transport validity, and vehicle classes are previewed. The XML supplies district names rather than a city field, so a resolved district is previewed as city and the review asks the operator to confirm the city. Confirming applies those unmasked values to the matching party fields, including State and City when they resolve in the geography master. SARATHI/01 and SARATHI/02 stay unchanged when the Telangana checkbox is off.

Workspace users may call TGSARATHI when they can create or edit the branch, using the same SARATHI purpose and production gate. The ULIP TGSARATHI v2.0 specification still needs a live sandbox check before production use. Re-run `UlipApiCatalogueSeeder` to refresh catalogue metadata in an existing database; it does not reset production authorization.

## UDYAM_01

|         |                                                                       |
| ------- | --------------------------------------------------------------------- |
| Method  | POST                                                                  |
| Path    | `/ulip/v1.0.0/UDYAM/01`                                               |
| Body    | `{ "UdyamNo": "UDYAM-AP-01-0019566" }` — format `UDYAM-XX-00-0000000` |
| Service | `UlipService::udyam01()`                                              |
| Lookup  | `UdyamLookupService` via `POST /udyam-lookup`                         |

HTTP 200 with nested `responseStatus: ERROR` and message text `Wrong Detail` is No Data. Other nested `ERROR` responses are provider failures, not No Data. A returned `UdyamNo` that does not match the request is a failed lookup. Documented enterprise rows are read from `EnterpriseDetails`. Social category, gender, disability, and employee counts are not returned to the form. Company and branch come from the server session. A client-supplied `company_id` is rejected.

The same Fetch Details control is used on company create, company settings, party create, party edit, and quick-create. After a successful lookup the form shows the returned details with checkboxes and a **Use data** action. Selected values fill existing fields only. Company forms can take name, contact person, email, registered address, PIN, state, and city. Party forms can take name, contact person, email, address, state, and city. The applied address is the street-level line; city and state go to their own fields. The Udyam number is not saved.

Workspace users may call UDYAM_01 when they can create or edit the company or party. Internal Team with `INTERNAL_ULIP_MANAGE` can still execute the gateway. Customer Udyam lookup in production stays off (`ulip.udyam_verification_purpose_enabled` is false in config, not an environment variable) until that use case is authorized. The ULIP UDYAM specification still needs a live sandbox check before production use. Re-run `UlipApiCatalogueSeeder` to refresh catalogue metadata in an existing database; it does not reset production authorization.

## ECHALLAN_01

|         |                                                                                       |
| ------- | ------------------------------------------------------------------------------------- |
| Method  | POST                                                                                  |
| Path    | `/ulip/v1.0.0/ECHALLAN/01`                                                            |
| Body    | `{ "vehicleNumber": "KL150000" }` — the key is camelCase                              |
| Service | `UlipService::echallan01()`                                                           |
| Lookup  | `EchallanLookupService` via `POST /echallan-lookup` (`vehicle_id` + `vehicle_number`) |

Source: ULIP Integration Requirement Document Version 4.0 (26/03/2026), section 1.3.1. Vehicle numbers must match `^[a-zA-Z0-9]{5,11}$` (trimmed and uppercased). Success data is in `response[0].response.data.Pending_data` and `Disposed_data`, using the official snake_case challan fields, including `name_of_violator`, `offence_details`, `rto_distric_name`, `dl_no`, and `court_address`. Nested `code: "305"` / `No Records Found!` is No Data. An outer `error: true` / `code: 400` body is treated as a provider rejection and keeps the provider message. Truck Master Fetch Details is used on the vehicle detail page. A successful lookup saves mapped pending and disposed challans for that truck. Opening the truck detail page shows the saved records without another ULIP call. A later Fetch Details updates existing challans by challan number and inserts new ones. A failed lookup keeps the previously saved records. Workspace users may call ECHALLAN_01 when they can create or edit the branch. Customer E-Challan lookup in production stays off (`ulip.echallan_lookup_purpose_enabled` is false in config, not an environment variable) until that use case is authorized. Live sandbox verification is still required before production use. Re-run `UlipApiCatalogueSeeder` to refresh catalogue metadata in an existing database; it does not reset production authorization or an existing enablement flag.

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

Source: ULIP Telangana VAHAN Integration Requirement Document Version 2.0 (30/03/2026). Vehicle numbers must match `^[A-Z0-9]{5,11}$` and start with `TG`. Truck Create Fetch Details automatically calls TGVAHAN/01 when the truck number starts with `TG`, and VAHAN/04 for every other state registration. No separate Telangana checkbox is shown. Matching truck fields are filled automatically. Document-type checkboxes then appear for supported types that have enough RC data. Selected types are registered through Vehicle Documents after the Own truck is saved. Changing the truck number clears the pending fetch and previously fetched truck fields. Documented dates such as `Apr 23 2024 4:07PM` are converted to ISO dates for the form. Success data arrives as XML inside `response[0].response`, with `<isError>N</isError>`. HTTP 200 XML with `<isError>Y</isError>` / `No data found` is No Data. An outer `error: "true"` / `code: "400"` body keeps the provider message. Truck Create Fetch maps every official TGVAHAN field that has a matching Truck Create or Vehicle Document field: registration date, vehicle type, make, model, manufacture year, chassis number, and engine number, plus RC, insurance, fitness, PUC, road tax, and National Permit (`PERMIT_TYPE` `NP`) values. PUC `PUCCVALIDFROM` maps to issue and effective dates when present. `GVW` and `ULW` are not converted into Capacity (MT). Owner name, addresses, mobile number, and other fields with no matching UI control are not shown or stored. Workspace users may call VAHAN_04, VAHAN_05, and TGVAHAN_01 when they can create or edit the branch, or when they can manage Vehicle Documents. Customer VAHAN lookup in production stays off (`ulip.vahan_lookup_purpose_enabled` is false in config, not an environment variable) until that use case is authorized. Customer Telangana VAHAN lookup in production stays off (`ulip.tgvahan_lookup_purpose_enabled` is false in config, not an environment variable) until that use case is authorized. Live sandbox verification is still required before production use.

## FASTAG_01, FASTAG_02 and TOLL_01

| Code      | Path                     | Body                                                        | Service                   |
| --------- | ------------------------ | ----------------------------------------------------------- | ------------------------- |
| FASTAG_01 | `/ulip/v1.0.0/FASTAG/01` | `{ "vehiclenumber": "MH12AB1234" }`                         | `UlipService::fastag01()` |
| FASTAG_02 | `/ulip/v1.0.0/FASTAG/02` | `{ "vehiclenumber": "MP09HF4987", "tagid": "" }`            | `UlipService::fastag02()` |
| TOLL_01   | `/ulip/v1.0.0/TOLL/01`   | `{ "tollCode": "180001", "tollName": "", "stateName": "" }` | `UlipService::toll01()`   |

FASTAG_01 supplies the last 72 hours of toll crossings for OwnFleet trips, FASTAG_02 supplies FASTag details on Truck Master, and TOLL_01 supplies published toll tariffs. Each API has its own RBAC permission. Customer production use stays off (`ulip.fastag_lookup_purpose_enabled` and `ulip.toll_lookup_purpose_enabled` are false in config) until authorized. See `docs/ULIP_FASTAG_TOLL_INTEGRATION.md`.
