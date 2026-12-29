# ULIP FASTag and Toll Charges Integration

TruckBill Nexus uses ULIP `FASTAG_01`, `FASTAG_02` and `TOLL_01` to show a truck's FASTag details, collect the toll crossings of an OwnFleet trip, estimate the published toll charge and record confirmed toll expenses against that trip.

## API specifications

| API         | Endpoint                      | Source document                                             |
| ----------- | ----------------------------- | ----------------------------------------------------------- |
| `FASTAG_01` | `POST /ulip/v1.0.0/FASTAG/01` | ULIP FASTAG Integration Requirement v5.0 (30/03/2026)       |
| `FASTAG_02` | `POST /ulip/v1.0.0/FASTAG/02` | ULIP FASTAG Integration Requirement v5.0 (30/03/2026)       |
| `TOLL_01`   | `POST /ulip/v1.0.0/TOLL/01`   | ULIP Toll Charges Integration Requirement v4.0 (18/05/2026) |

## Implementation architecture

All external ULIP traffic stays in `app/Domains/Ulip/UlipService.php` through `fastag01()`, `fastag02()` and `toll01()`. The three APIs reuse the existing token cache, HTTP execution, AWS proxy, catalogue, purpose checks, audit logging and error handling. No new environment variables were added.

| Component                                          | Responsibility                                          |
| -------------------------------------------------- | ------------------------------------------------------- |
| `App\Domains\Ulip\Support\FastagIdentifier`        | Normalizes and validates vehicle numbers and FASTag IDs |
| `App\Domains\Ulip\Enums\TollCategory`              | TOLL_01 vehicle categories and their response keys      |
| `App\Domains\Ulip\Fastag\FastagLookup`             | Workspace execution context and user-facing failures    |
| `App\Domains\Ulip\Fastag\VehicleFastagService`     | Truck FASTag details, selection and toll category       |
| `App\Domains\OwnFleet\Toll\TripTollSyncService`    | Crossing retrieval and trip assignment                  |
| `App\Domains\OwnFleet\Toll\TripTollAutoSync`       | Gated scheduled and completion fetches                  |
| `App\Domains\OwnFleet\Toll\TollPlazaMatcher`       | Plaza name, distance and state matching                 |
| `App\Domains\OwnFleet\Toll\TripTollRateService`    | Plaza resolution and estimated charge snapshots         |
| `App\Domains\OwnFleet\Toll\TripTollExpenseService` | Recording and reconciling toll expenses                 |
| `App\Domains\OwnFleet\Toll\TripTollPresenter`      | Permission-aware payload for the trip pages             |

Feature flags are `fastag_crossings`, `fastag_details` and `toll_rates`. When ULIP or an API is disabled, its routes return 404 and its UI is hidden. Manually recorded trip expenses remain available.

## API request and response mapping

### FASTAG_01

Request: `{ "vehiclenumber": "MH12AB1234" }`. The vehicle number must match `^[A-Z0-9]{5,11}$|^[A-Z0-9]{17,20}$`.

A response is successful only when the nested `responseStatus` is `SUCCESS`, `result` is `SUCCESS`, and both `respCode` and `vehicle.errCode` are `000`. `errCode` `740` is treated as no data. Any other nested failure is a provider failure, even with HTTP 200.

| ULIP field         | Stored field                                  |
| ------------------ | --------------------------------------------- |
| `seqNo`            | `seq_no`                                      |
| `readerReadTime`   | `crossed_at`                                  |
| `laneDirection`    | `lane_direction`                              |
| `tollPlazaGeocode` | `toll_plaza_geocode`, `latitude`, `longitude` |
| `tollPlazaName`    | `toll_plaza_name`                             |
| `vehicleType`      | `vehicle_type`                                |
| `vehicleRegNo`     | `vehicle_reg_no`                              |

`readerReadTime` has no offset in the specification and is read as Asia/Kolkata. A timestamp with an explicit offset is honoured as given. Values are stored in UTC and displayed in Asia/Kolkata.

The response is marked incomplete when a row is invalid or belongs to another vehicle, when `totalMsg` is greater than 1, when `msgNum` differs from `totalMsg`, or when `totalTagsInMsg` or `totalTagsInresponse` differs from the number of rows.

### FASTAG_02

Request: exactly one of `vehiclenumber` or `tagid` (`^[A-Z0-9]{0,25}$`); the other is sent empty. Code `239` is treated as no data. Each `vehicle.vehicledetails[]` entry becomes one tag.

| ULIP detail    | Stored field                |
| -------------- | --------------------------- |
| `TAGID`        | `tag_id` (masked in the UI) |
| `REGNUMBER`    | `registration_number`       |
| `VEHICLECLASS` | `vehicle_class`             |
| `TAGSTATUS`    | `tag_status`                |
| `EXCCODE`      | `exception_code`            |
| `BANKID`       | `bank_id`                   |
| `ISSUEDATE`    | `issued_on`                 |
| `COMVEHICLE`   | `is_commercial` (`T` / `F`) |

`TID` is not stored.

### TOLL_01

Request: exactly one of `tollCode` (`^\d{1,7}$`), `tollName` or `stateName`; the others are sent empty. Each plaza in `response[0].response` maps `tollCode`, `tollName`, `stateName`, `latitude`, `longitude`, `piu`, `ro`, `dtEffectiveRates` and `dtRateRevision` (`d-m-Y`).

| Category                     | Single                  | Return                  | Monthly                  | Commercial registration  |
| ---------------------------- | ----------------------- | ----------------------- | ------------------------ | ------------------------ |
| Car / Jeep / Van             | `carRateSingle`         | `carRateMulti`          | `carRateMth`             | `carRateCommReg`         |
| Light Commercial Vehicle     | `lcvRateSingle`         | `lcvRateMulti`          | `lcvRateMth`             | `lcvRateCommReg`         |
| Bus / Truck                  | `busRateSingle`         | `busRateMulti`          | `busRateMth`             | `busRateCommReg`         |
| Multi-Axle Vehicle           | `multiAxlerateSingle`   | `multiAxlerateMulti`    | `multiAxlerateMth`       | `multiAxlerateCommReg`   |
| Heavy Construction Machinery | `hcmEmeSingle`          | `hcmEmeReturn`          | `hcmEmeMonthly`          | `hcmEmeCommReg`          |
| Four to Six Axle Vehicle     | `fourToSixExelSingle`   | `fourToSixExelReturn`   | `fourToSixExelMonthly`   | `fourToSixExelCommReg`   |
| Seven or More Axle Vehicle   | `sevenOrMoreExelSingle` | `sevenOrMoreExelReturn` | `sevenOrMoreExelMonthly` | `sevenOrMoreExelCommReg` |

## Truck Master integration

The Truck Master view page has a **FASTag Details** section. **Fetch FASTag Details** uses the truck's registered number.

- Tags are grouped into active and inactive or unverified lists.
- `TAGSTATUS` `A` with no exception code (or `00`) is treated as active and `I` as inactive. Other values are shown as unverified.
- A single active tag is selected automatically. With several active tags, an authorized user selects one. Inactive or unverified tags cannot be selected.
- Fetching never changes other vehicle master fields. A failed lookup keeps the saved details.
- The user chooses the truck's toll category. It is stored in `vehicles.toll_category` and audited.

## Trip-wise transaction fetching

**Toll Transactions** appears on Trip Details and Manage Expenses for in-progress and completed trips. **Fetch Toll Transactions** uses the trip's vehicle.

- A crossing belongs to a trip of the same company and vehicle when it falls between departure (`departure_at`, or `start_at` when absent) and `actual_arrival_at`, or the current time for an ongoing trip.
- The same window applies to one-way, round and multi-point trips.
- Crossings outside every trip window are not stored.
- If more than one trip covers a crossing, it is left unassigned and shown as **Needs review** on each candidate trip until a user assigns it.
- One fetch assigns crossings to every overlapping trip of that vehicle.
- Crossings are unique per company, vehicle and `seqNo`. Repeat visits with different sequence numbers stay separate. Refetching keeps previously stored crossings.
- A cache lock per vehicle and row locks on the trips and vehicle serialize concurrent fetches.
- If the period since departure or the last fetch starts more than 72 hours ago, or the provider response is incomplete, the trip is flagged and the UI warns that history may be incomplete.

## Automatic synchronization

Automatic sync is disabled (`ulip.fastag_auto_sync_enabled` is `false` in `config/ulip.php`) until ULIP approves scheduled usage. Manual fetching works independently.

When enabled:

- `ulip:sync-trip-tolls` runs hourly and queues one `SyncTripTollTransactionsJob` per vehicle with an in-progress trip that has not been fetched within `ulip.fastag_auto_sync_interval_hours` (12).
- Completing a trip queues a final fetch after the completion commits.
- Jobs run once without retries, use the company owner as actor, and respect the catalogue, permissions, subscription capability and production gates.
- Failures are logged and never block trip completion.

## Toll plaza and vehicle category mapping

1. A previously confirmed mapping for the same normalized plaza name and location is reused.
2. Cached company plazas are compared. If none matches clearly, TOLL_01 is searched with the most distinctive word of the plaza name.
3. Names are lowercased and stripped of punctuation and words such as toll, plaza and pllaza.
4. A plaza is matched automatically only when exactly one candidate is within 3 km and has a similar name, or when coordinates are missing and a single exact name match exists. If the FASTag name contains a state, plazas in other states are excluded.
5. Otherwise candidates are offered in **Review Unmatched Toll Plaza**, where the user can also search by toll code, name or state. Confirming saves a company mapping for future crossings.

FASTag vehicle classes are not mapped to toll categories automatically. The truck's chosen toll category is applied only when an active FASTag is selected and the crossing's `vehicleType` equals that tag's class. Otherwise the user selects a category for the trip's pending crossings.

## Toll charges calculation

The estimate is the single journey rate for the category. Return, monthly and commercial registration rates are stored in the snapshot but never applied automatically. Each crossing stores the matched plaza, category, estimate, effective date, revision date and rate snapshot.

The available published tariff is used even when its effective and revision dates do not cover the crossing date. The estimate is unavailable when the plaza is unmatched, the category is missing, or no positive single journey rate is published.

Estimates are calculated after a fetch when the user may use TOLL_01. **Refresh Toll Rates** reloads tariffs for pending crossings. Each run makes at most 10 TOLL_01 calls. Estimates are labelled as published tariffs and are never posted automatically.

## Trip expense and accounting integration

**Record Toll Expense** works for one crossing or several selected crossings. The estimate is prefilled and the user confirms the actual amount.

- Expenses are created by `TripExpenseService::add()` under the active `Toll / FASTag` category (or another active category containing toll or fastag), so the existing payment, vendor credit, audit and accounting posting flow applies.
- The expense date is the crossing date, kept within the trip's allowed expense window.
- The crossing stores `trip_expense_id` and `confirmed_amount`, and the expense remarks include the plaza, time and `seqNo`.
- The trip and crossings are locked while recording. A crossing with an active expense cannot be recorded again, and an expense can be linked to only one crossing.
- An existing manual toll expense can be linked to a crossing instead of creating a new one.
- Recorded crossings are not changed by refetches or tariff refreshes.
- Existing edit and delete rules apply. Deleting a linked expense makes the crossing recordable again.
- Trip profitability uses recorded expenses only.

## Permissions

| Permission              | Allows                                                  | Also requires                                                                |
| ----------------------- | ------------------------------------------------------- | ---------------------------------------------------------------------------- |
| `masters.fastag_lookup` | FASTAG_02 details, tag selection, vehicle toll category | `platform.operations.view`, `masters.vehicles` capability                    |
| `trip.toll_fetch`       | FASTAG_01 fetch and assignment review                   | `trip.view`, `ownfleet.trips` capability                                     |
| `trip.toll_rates`       | TOLL_01 rates, plaza review, category selection         | `trip.view`, `platform.operations.view_freight`, `ownfleet.trips` capability |
| `trip.edit`             | Recording toll expenses                                 | `trip.view`, `platform.operations.view_freight`, `ownfleet.trips` capability |

The three new permissions are granted to Customer Admin by default. Users without freight visibility see crossings without amounts and cannot record toll expenses. Trips are resolved within the active company and branch. Only normalized fields reach the browser, and the APIs are not exposed externally.

## Database changes

| Migration                                                            | Change                                                                                                                        |
| -------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------- |
| `2026_12_28_164512_create_vehicle_fastags_table`                     | `vehicle_fastags` (unique company, vehicle, tag) and `vehicles.toll_category`                                                 |
| `2026_12_28_164942_create_trip_toll_tables`                          | `toll_plazas`, `toll_plaza_mappings`, `trip_toll_transactions`, `trips.toll_last_fetched_at`, `trips.toll_history_incomplete` |
| `2026_12_28_171500_add_category_confirmed_to_trip_toll_transactions` | `trip_toll_transactions.category_confirmed`                                                                                   |

`trip_toll_transactions` is unique on `(company_id, vehicle_id, seq_no)` and on `trip_expense_id`, and indexed by trip and by vehicle over time.

## Known API limitations

- FASTAG_01 covers only the previous 72 hours and has no paging request for multi-message responses.
- The specification does not state the `readerReadTime` timezone or the meaning of `TAGSTATUS`, `EXCCODE` and `VEHICLECLASS` codes. The interpretations above should be confirmed on staging.
- FASTAG_01 provides no toll code, state or deducted amount.
- TOLL_01 returns the current published tariff only. Historical tariffs cannot be retrieved, so the estimate uses the available tariff.
- The specification does not document a TOLL_01 not-found response or whether `tollName` search is partial.

## Sandbox verification

1. Configure `ULIP_ENABLED=true`, `ULIP_BASE_URL=https://www.ulipstaging.dpiit.gov.in`, staging credentials and, locally, `ULIP_PROXY_URL` as described in `docs/ULIP_DEVELOPER_GUIDE.md`.
2. Run the deployment commands below on the staging environment.
3. On Truck Master for `MP09HF4987`, use **Fetch FASTag Details** and confirm the tag fields and status interpretation.
4. On an in-progress trip for `CG07BC9186`, use **Fetch Toll Transactions** and compare crossing times with the source.
5. In **Review Unmatched Toll Plaza**, search toll code `180001` and confirm the tariff.

## Deployment

```bash
php artisan migrate --force
php artisan db:seed --class=RbacSeeder --force
php artisan rbac:upgrade-default-roles
php artisan rbac:upgrade-default-roles --apply
php artisan db:seed --class=UlipApiCatalogueSeeder --force
php artisan config:cache
php artisan route:cache
php artisan queue:restart
```

Build the frontend assets with `npm run build` as part of the normal release.

In production the three APIs are seeded disabled with production authorization `not_authorized`. Later reseeds keep their enablement, consumers and purposes, and also keep the existing MCA configuration. After ULIP approval, enable the API in the internal ULIP catalogue, set `ulip.fastag_lookup_purpose_enabled` or `ulip.toll_lookup_purpose_enabled` to `true` in `config/ulip.php`, and rebuild the config cache. Production dispatch also requires `ULIP_PRODUCTION_ENABLED=true`.

## Test results

Targeted Pest files were run on 28 December 2026 against PostgreSQL `:5433` with `php artisan test --parallel`. ULIP responses came from the existing `tests/Support/UlipHttpFake.php` mock.

| Test file                                                                        | Tests | Assertions | Result |
| -------------------------------------------------------------------------------- | ----- | ---------- | ------ |
| `tests/Feature/Ulip/UlipFastagGatewayTest.php`                                   | 19    | 68         | Passed |
| `tests/Feature/Ulip/UlipTollGatewayTest.php`                                     | 7     | 40         | Passed |
| `tests/Feature/Ulip/VehicleFastagTest.php`                                       | 5     | 43         | Passed |
| `tests/Feature/Ulip/TripTollSyncTest.php`                                        | 11    | 66         | Passed |
| `tests/Feature/Ulip/TripTollRateTest.php`                                        | 12    | 76         | Passed |
| `tests/Feature/Ulip/TripTollExpenseTest.php`                                     | 4     | 55         | Passed |
| `tests/Feature/Ulip/TripTollAccessTest.php`                                      | 4     | 74         | Passed |
| `tests/Feature/Ulip/UlipFeatureVisibilityTest.php`                               | 6     | 87         | Passed |
| `tests/Feature/Ulip/UlipGatewayHardeningTest.php`                                | 11    | 25         | Passed |
| `tests/Feature/Ulip/UlipGatewayMcaTest.php`                                      | 15    | 43         | Passed |
| `tests/Feature/Ulip/UlipProxyTransportTest.php`                                  | 7     | 33         | Passed |
| `tests/Feature/Rbac/DefaultRolePermissionMatrixTest.php`                         | 8     | 264        | Passed |
| `tests/Feature/Rbac/CustomerPermissionCatalogueCoverageTest.php`                 | 4     | 748        | Passed |
| `tests/Feature/Rbac/DefaultRoleUpgradeAndResetTest.php`                          | 4     | 28         | Passed |
| `tests/Feature/Rbac/ProtectedRouteContractTest.php`                              | 3     | 807        | Passed |
| `tests/Feature/LocalDemoWorkspaceSeederTest.php` (idempotency and archive cases) | 2     | 89         | Passed |

Browser QA on a disposable local database with mocked ULIP responses covered FASTag fetching, selecting among several active tags, saving the toll category, fetching trip crossings, confirming an ambiguous plaza, searching plazas by state, bulk expense recording with an edited amount, credit payable validation, and profitability. Disabling `FASTAG_01` hid Toll Transactions and left the recorded expenses available.

No live or staging ULIP calls were made.
