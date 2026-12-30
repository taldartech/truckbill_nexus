# ULIP Implementation Progress — Simplification

| Milestone                              | Commit     | Notes                                                                            |
| -------------------------------------- | ---------- | -------------------------------------------------------------------------------- |
| Env + client wiring                    | `46361349` | Essential env vars; APP_ENV environment                                          |
| Remove quotas / scopes                 | `ed5b3c3b` | Drop quota tables/services                                                       |
| Admin UI trim                          | `968f0bc9` | MCA Search, Catalogue, Logs only                                                 |
| MCA Search UX                          | `ba4063d8` | Company / Director split; Fetch Directors                                        |
| Regression tests                       | `2adbc4c7` | ULIP feature coverage                                                            |
| Docs                                   | `2727af06` | Architecture / guide / SOP / deploy / schema                                     |
| Centralized `UlipService`              | `372785b6` | All upstream API calling consolidated into one production service file           |
| EWAYBILL / SARATHI / TGSARATHI / UDYAM | `ba45d8b2` | Original implementation merged from `ulip_api_intigration`                       |
| Lookup corrections                     | `043dd19d` | Licence validation, Udyam error mapping, e-way apply gating, quick-create lookup |
| FASTAG_01 / FASTAG_02                  | `64cf7c92` | Gateway validation, parsing and dedicated permissions                            |
| TOLL_01                                | `8d7c0bbf` | Toll plaza and tariff gateway                                                    |
| Truck Master FASTag                    | `fe3c878d` | FASTag Details section and vehicle toll category                                 |
| Trip toll synchronization              | `ffac90ab` | Trip-wise crossings and gated automatic sync                                     |
| Toll matching and tariffs              | `361f11ef` | Plaza matching and estimated charges                                             |
| Toll expenses                          | `f538d6df` | Individual and bulk trip expense recording                                       |
| Toll access hardening                  | `f92ba775` | Permission and duplicate-expense enforcement                                     |
| FASTag and toll demo data              | `d3661b42` | Demo FASTag, plaza and crossings                                                 |
| Toll UI polish                         | `290ca8ab` | Compact row actions                                                              |
| Catalogue reseed safety                | `05ce7b22` | Existing MCA configuration is preserved                                          |

## Still pending (product)

- ECHALLAN_01 is implemented in `UlipService` against ULIP Integration Requirement Document Version 4.0, with faked Pest coverage. Truck Master vehicle detail Fetch Details calls `POST /echallan-lookup`, saves mapped pending/disposed challans, and redisplays those saved records on later visits. A failed lookup keeps the previously saved records. Live staging verification is still pending.
- VAHAN_04 is implemented in `UlipService` against ULIP VAHAN Integration Requirement Document Version 7.0, with faked Pest coverage. Truck Create Fetch Details fills existing truck fields from VAHAN/04 when the truck number does not start with `TG`, then shows checkboxes for Vehicle Document types that have enough VAHAN data. Selected types are previewed on the create form and, after the Own truck is saved, registered through the existing document service. Vehicle Documents “Fetch Vehicle Details from VAHAN” still uses the Own Vehicle selector and populates document fields for review before save. Changing Document Type after that fetch reapplies the mapped VAHAN issue, effective, and expiry dates for the newly selected type. The provider payload is not stored. Live staging verification is still pending.
- VAHAN_05 is implemented in `UlipService` against ULIP VAHAN Integration Requirement Document Version 7.0, with faked Pest coverage. Truck Create keeps the Truck Number Fetch Details button. A separate Fetch Details button next to Chassis Number and Engine Number calls VAHAN/05 and fills the same mapped truck fields as VAHAN/04. After that fetch, Truck Create shows the same Vehicle Document checkboxes as Truck Number Fetch. Selected types are registered from VAHAN/05 after the Own truck is saved. Changing the truck number after a Truck Number Fetch clears previously fetched truck fields, including leftover chassis and engine values. TGVAHAN/01 routing is unchanged. The provider payload is not stored. Live staging verification is still pending.
- TGVAHAN_01 is implemented in `UlipService` against ULIP Telangana VAHAN Integration Requirement Document Version 2.0, with faked Pest coverage. Truck Create keeps one Fetch Details button. A truck number starting with `TG` calls TGVAHAN/01; every other state registration calls VAHAN/04. Fetch maps official TGVAHAN values onto matching Truck Create fields, including chassis and engine number, and onto matching Vehicle Document fields, including National Permit when `PERMIT_TYPE` is `NP`. Matching truck fields are filled automatically. Checkboxes remain only for available document types. Changing the truck number clears the pending fetch. Selected Telangana document types are registered through the existing document service after the Own truck is saved. The provider payload is not stored. Live staging verification is still pending.
- FASTAG_01, FASTAG_02 and TOLL_01 are implemented in `UlipService` with faked Pest coverage. Truck Master shows FASTag details and OwnFleet trips show Toll Transactions that can be recorded as trip expenses. Automatic toll sync and customer production use remain disabled until ULIP authorizes them. Live staging verification is still pending. See `docs/ULIP_FASTAG_TOLL_INTEGRATION.md`.
- Live staging verification with real ULIP credentials and the whitelisted AWS connection.
- Production enablement under SOP gates.
