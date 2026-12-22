# ULIP Implementation Progress — Simplification

| Milestone                 | Commit     | Notes                                                                  |
| ------------------------- | ---------- | ---------------------------------------------------------------------- |
| Env + client wiring       | `46361349` | Essential env vars; APP_ENV environment                                |
| Remove quotas / scopes    | `ed5b3c3b` | Drop quota tables/services                                             |
| Admin UI trim             | `968f0bc9` | MCA Search, Catalogue, Logs only                                       |
| MCA Search UX             | `ba4063d8` | Company / Director split; Fetch Directors                              |
| Regression tests          | `2adbc4c7` | ULIP feature coverage                                                  |
| Docs                      | `2727af06` | Architecture / guide / SOP / deploy / schema                           |
| Centralized `UlipService` | `372785b6` | All upstream API calling consolidated into one production service file |

## Still pending (product)

- ECHALLAN_01 is implemented in `UlipService` against ULIP Integration Requirement Document Version 4.0, with faked Pest coverage. Truck Master vehicle detail Fetch Details calls `POST /echallan-lookup`, saves mapped pending/disposed challans, and redisplays those saved records on later visits. A failed lookup keeps the previously saved records. Live staging verification is still pending.
- VAHAN_04 is implemented in `UlipService` against ULIP VAHAN Integration Requirement Document Version 7.0, with faked Pest coverage. Truck Create Fetch Details fills existing truck fields from VAHAN/04 when the truck number does not start with `TG`, then shows checkboxes for Vehicle Document types that have enough VAHAN data. Selected types are previewed on the create form and, after the Own truck is saved, registered through the existing document service. Vehicle Documents “Fetch Vehicle Details from VAHAN” still uses the Own Vehicle selector and populates document fields for review before save. Changing Document Type after that fetch reapplies the mapped VAHAN issue, effective, and expiry dates for the newly selected type. The provider payload is not stored. Live staging verification is still pending.
- VAHAN_05 is implemented in `UlipService` against ULIP VAHAN Integration Requirement Document Version 7.0, with faked Pest coverage. Truck Create keeps the Truck Number Fetch Details button. A separate Fetch Details button next to Chassis Number and Engine Number calls VAHAN/05 and fills the same mapped truck fields as VAHAN/04. After that fetch, Truck Create shows the same Vehicle Document checkboxes as Truck Number Fetch. Selected types are registered from VAHAN/05 after the Own truck is saved. Changing the truck number after a Truck Number Fetch clears previously fetched truck fields, including leftover chassis and engine values. TGVAHAN/01 routing is unchanged. The provider payload is not stored. Live staging verification is still pending.
- TGVAHAN_01 is implemented in `UlipService` against ULIP Telangana VAHAN Integration Requirement Document Version 2.0, with faked Pest coverage. Truck Create keeps one Fetch Details button. A truck number starting with `TG` calls TGVAHAN/01; every other state registration calls VAHAN/04. Fetch maps official TGVAHAN values onto matching Truck Create fields, including chassis and engine number, and onto matching Vehicle Document fields, including National Permit when `PERMIT_TYPE` is `NP`. Matching truck fields are filled automatically. Checkboxes remain only for available document types. Changing the truck number clears the pending fetch. Selected Telangana document types are registered through the existing document service after the Own truck is saved. The provider payload is not stored. Live staging verification is still pending.
- Remaining 8 catalogue APIs (pending; non-executable until added to `UlipService`).
- Live staging verification with real ULIP credentials and the whitelisted AWS connection.
- Production enablement under SOP gates.
