# ULIP API Integration — Developer Review

This report reviews Rohit Suthar’s original ULIP implementation and the corrections made while merging it into `development`. Technical operating notes remain in the existing `docs/ULIP_*.md` files.

## A. Executive Summary

| Field                         | Value                                                                                                      |
| ----------------------------- | ---------------------------------------------------------------------------------------------------------- |
| Developer                     | Rohit Suthar (`TTC-Rohit`, `rohit@taldartech.in`)                                                          |
| Source branch                 | `ulip_api_intigration`                                                                                     |
| Target branch                 | `development`                                                                                              |
| Pull request                  | [#23](https://github.com/taldartech/truckbill_nexus/pull/23) — open, empty description, no review comments |
| Review date                   | 22 December 2026                                                                                           |
| Original HEAD                 | `ba45d8b2115aec3982e0ed38220879f16e3afefd`                                                                 |
| Merge-base                    | `df92213d705e57c30c3302a70db84cb889e26539`                                                                 |
| Pre-merge local `development` | `d5c618f962fe0abba1003418ecf36595d041e12f`                                                                 |
| Merge commit                  | `4ef26d81c486010816a5024c85cae2cdb2ae0aab`                                                                 |

**Original implementation scope.** Four commits added EWAYBILL_01, SARATHI_01, SARATHI_02, TGSARATHI_01, and UDYAM_01 on top of the existing MCA/GST `UlipService` architecture. The branch also added lookup services, workspace JSON endpoints, Party Master / Driver Master / company / bilty UI, catalogue rows, faked-HTTP tests, and ULIP documentation updates.

**Functionality successfully delivered.** All five requested APIs are present in `UlipService`, use the documented `/ulip/v1.0.0/{SERVICE}/{NN}` paths, reuse token cache and SOCKS5 transport, keep production customer purposes off by default, and expose workspace lookup flows. Returned E-Way Bill, Udyam, SARATHI_01, and TGSARATHI identifiers were already compared with the request. Sensitive SARATHI biometric fields, masked Telangana values, and Udyam gender/social/employee fields were dropped.

**Overall development assessment.** The branch is a substantial and mostly well-structured delivery. Rohit followed the approved single-file ULIP calling architecture and the existing GST lookup pattern. The remaining defects were concentrated in validation tightness, response classification, and whether the UI applied provider data safely. Those defects were correctable without rewriting the integration. Live ULIP sandbox verification was not claimed and is still pending.

**Counts from this review**

| Item                                             |                                                       Count |
| ------------------------------------------------ | ----------------------------------------------------------: |
| Issues identified in the original implementation |                                                          18 |
| Issues resolved during merge                     |                                                          15 |
| Corrections implemented                          |                                                          15 |
| Enhancements implemented                         |                                                           7 |
| Pending issues                                   | 3 low items, plus live-sandbox and production-purpose gates |

Issue 5 in the pre-correction notes (`UdyamLookupController` ignoring `company_id`) was re-checked against the real kernel and is **not** counted as a Rohit defect. Client-supplied `company_id` is rejected by `RejectClientTenantIdentifiers`.

## B. API Implementation Status

Official public catalogue pages confirm the five operations. Full PDF request/response bodies were not available from those pages during this review. Mapping was checked against the project catalogue, the incoming fakes, and the documented envelope keys already recorded in `docs/ULIP_API_CATALOGUE.md`.

| API                               | Original Implementation Status                                                                               | Issues Identified                                                                                                                                                                                                                  | Corrections / Enhancements                                                                                                                                                                              | Final Status                                                                                                                                                  |
| --------------------------------- | ------------------------------------------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| EWAYBILL_01                       | Implemented. POST `/ulip/v1.0.0/EWAYBILL/01` with `ewbNo`. Lookup on bilty/partload/ownfleet forms.          | Server normalizer did not strip internal spaces. UI auto-applied dates from cancelled or expired bills. Result panel hid status before apply.                                                                                      | Strip all whitespace. Apply dates only for active, unexpired bills. Show status, HSN, and PIN when dates are not applied.                                                                               | Implemented in code. Live sandbox pending.                                                                                                                    |
| SARATHI_01                        | Implemented. POST `/ulip/v1.0.0/SARATHI/01` with `dlnumber` and `dob`.                                       | DOB regex accepted impossible dates such as `2020-02-31`.                                                                                                                                                                          | Calendar-date check on server and browser.                                                                                                                                                              | Implemented in code. Live sandbox pending.                                                                                                                    |
| SARATHI_02                        | Implemented. POST `/ulip/v1.0.0/SARATHI/02` with compact `dlnumber`. Default UI path.                        | Validation accepted any 1–25 character string. Success mapping substituted the requested number and never compared a returned licence.                                                                                             | Compact 8–25 alphanumeric rule with at least one letter. Compare a returned licence when the provider supplies one.                                                                                     | Implemented in code. Live sandbox pending. Documented/fake success body still has no licence number, so mismatch can be proven only when a number is present. |
| TGSARATHI_01                      | Implemented. POST `/ulip/v1.0.0/TGSARATHI/01`. XML `NewDataSet` parsed inside `UlipService`.                 | Validation accepted any 1–25 alphanumeric value. Empty `DLNumber` was treated as not-found even when `isError` was not `Y`. District name was used as city with no warning. Gateway tests omitted disabled and unauthorized cases. | Same compact licence rule as SARATHI_02. Empty licence without a not-found envelope is an incomplete response. City-from-district warning added. Disabled, unauthorized, and short-licence tests added. | Implemented in code. Live sandbox pending.                                                                                                                    |
| UDYAM_01                          | Implemented. POST `/ulip/v1.0.0/UDYAM/01` with `UdyamNo`. Company, settings, party, and quick-create lookup. | Every nested `responseStatus: ERROR` was mapped to No Data. Catalogue text says only `Wrong Detail` is No Data.                                                                                                                    | Nested ERROR is No Data only for not-found wording; other ERROR text is a provider failure.                                                                                                             | Implemented in code. Live sandbox pending.                                                                                                                    |
| MCA_03 / MCA_04 / MCA_05 / GST_01 | Already on `development`. Incoming tests confirmed they still succeed after the new APIs.                    | No new functional defect in those adapters. Local MCA Inertia test could 500 when SSR was enabled.                                                                                                                                 | MCA page test disables SSR.                                                                                                                                                                             | Unchanged behaviour.                                                                                                                                          |

## C. Issues Identified in Original Implementation

Line references below are from original HEAD `ba45d8b2` unless noted.

| ID      | Module / File                                                                       | Issue                                                                         | Severity | Business / Technical Impact                                                     | Resolution Status                                                |
| ------- | ----------------------------------------------------------------------------------- | ----------------------------------------------------------------------------- | -------- | ------------------------------------------------------------------------------- | ---------------------------------------------------------------- |
| ULIP-01 | `app/Domains/Ulip/Support/DlNumberNormalizer.php` 64–73                             | SARATHI_02 accepted any 1–25 character value                                  | High     | Default licence lookup could dispatch short or digit-only probes to ULIP        | Resolved in `043dd19d`                                           |
| ULIP-02 | `app/Domains/Ulip/UlipService.php` 1960–1971                                        | SARATHI_02 success reused the requested licence and ignored a returned number | High     | A mismatched provider payload could be shown as the requested driver’s licence  | Resolved in `043dd19d`                                           |
| ULIP-03 | `app/Domains/Ulip/UlipService.php` 1493–1499                                        | Every Udyam nested `ERROR` became No Data                                     | High     | Provider outages or unexpected errors could be shown as “not found”             | Resolved in `043dd19d`                                           |
| ULIP-04 | `resources/js/components/ewaybill/ewaybill-lookup.tsx` 196–207                      | Cancelled or expired e-way bills auto-applied dates                           | High     | Operators could save invalid E-Way Bill dates onto a bilty or trip              | Resolved in `043dd19d`                                           |
| ULIP-05 | `resources/js/components/masters/party-master/party-master-form-fields.tsx` 166–168 | Quick-create sheet hid driving-licence lookup                                 | High     | Driver quick-create could not use the delivered SARATHI flow                    | Resolved in `043dd19d`                                           |
| ULIP-06 | `app/Domains/Ulip/UlipService.php` 1078–1080                                        | SARATHI_01 DOB regex accepted impossible dates                                | Medium   | Invalid dates could be dispatched instead of rejected locally                   | Resolved in `043dd19d`                                           |
| ULIP-07 | `app/Domains/Ulip/Support/TgsarathiXml.php` 42–45                                   | Empty TGSARATHI `DLNumber` treated as not-found                               | Medium   | An incomplete provider payload could be reported as “no licence found”          | Resolved in `043dd19d`                                           |
| ULIP-08 | `SarathiLookupService` TGSARATHI geography mapping                                  | District name used as city with no warning                                    | Medium   | Party city could be filled from a district without operator confirmation        | Resolved in `043dd19d`                                           |
| ULIP-09 | `DlNumberNormalizer::tgsarathiForm` 84–87                                           | TGSARATHI accepted any 1–25 alphanumeric value                                | Medium   | Short probes could be dispatched                                                | Resolved in `043dd19d`                                           |
| ULIP-10 | `app/Domains/Ulip/Support/EwbNormalizer.php`                                        | Server trim did not remove internal spaces                                    | Medium   | A spaced 12-digit number accepted by the UI could fail server validation        | Resolved in `043dd19d`                                           |
| ULIP-11 | `ewaybill-lookup.tsx` success path                                                  | Successful lookup applied dates without showing status                        | Medium   | Operator could not see cancelled/expired status before dates landed on the form | Resolved in `043dd19d`                                           |
| ULIP-12 | `docs/ULIP_TEST_REPORT.md`                                                          | Incoming report recorded 117 passed, 1 failed                                 | Medium   | Submission claimed coverage while a local ULIP suite was red                    | Resolved by SSR isolation and later re-run                       |
| ULIP-13 | `tests/Feature/Ulip/UlipSarathiLookupTest.php`                                      | Driver Master create route was not asserted                                   | Medium   | Docs claimed Driver Master integration without a route check                    | Resolved in `043dd19d`                                           |
| ULIP-14 | `tests/Feature/Ulip/UlipTgsarathiGatewayTest.php`                                   | No disabled-catalogue or unauthorized TGSARATHI tests                         | Medium   | Authorization and catalogue disablement for Telangana lookup were unverified    | Resolved in `e4f8238a`                                           |
| ULIP-15 | PR #23 and commit `ba45d8b2`                                                        | Empty PR body; title typo `intigration`; commit message double space          | Low      | Reviewers had no summary of scope, risks, or test evidence                      | Open on the source PR; not rewritten                             |
| ULIP-16 | Gateway denial tests                                                                | Customer denial uses `InternalAdmin` consumer type                            | Low      | Test fails at consumer-type check before workspace purpose rules                | Remaining; workspace HTTP tests cover the operator path          |
| ULIP-17 | SARATHI_01 normalized payload                                                       | Success JSON includes date of birth                                           | Low      | Browser receives DOB that the review panel does not display                     | Remaining; SARATHI_01 already required the operator to enter DOB |
| ULIP-18 | Lookup controllers                                                                  | Session/tenant context copied from GST controller                             | Low      | Maintainability cost only; no second ULIP HTTP client                           | Accepted; matches the existing GST pattern                       |

### ULIP-01 — SARATHI_02 validation accepted any short string

**Original implementation.** `isValidSarathi02()` normalized the value and accepted length 1–25.

**Why it was incorrect.** SARATHI_02 is the default Driver Master path. A one-character or digit-only value is not a driving-licence number. SARATHI_01 already used a documented licence pattern.

**Requirement affected.** Request validation before dispatch; avoid unnecessary provider calls.

**Consequence.** Operators or scripts could send weak probes. Failed provider calls would still consume the ULIP attempt path and audit rows.

**Required correction.** Require a compact 8–25 letter/digit value containing at least one letter, on both server and browser.

### ULIP-02 — SARATHI_02 did not compare a returned licence number

**Original implementation.** `normalizeSarathi02Body()` always wrote `dl_number` from the requested value. `SarathiLookupService` then compared that substituted value with the request, so the mismatch check could not fail.

**Why it was incorrect.** EWAYBILL_01, UDYAM_01, SARATHI_01, and TGSARATHI_01 already rejected a returned identifier that did not match the request.

**Consequence.** If ULIP returned a different licence, TruckBill could preview and apply the wrong holder details under the number the operator typed.

**Required correction.** When the provider returns a licence number, reject a mismatch. Keep the requested number only when the documented success body has no licence field.

### ULIP-03 — Udyam treated every nested ERROR as No Data

**Original implementation.**

```php
if ($status === 'ERROR') {
    return new UlipAdapterResult(
        status: UlipResultStatus::NoData,
        ...
    );
}
```

**Why it was incorrect.** The catalogue records `Wrong Detail` as the not-found text. GST_01 already distinguishes `record_not_found` from other provider errors.

**Consequence.** A temporary Udyam provider error could tell the operator that the registration does not exist, and the operator might create a company or party without the official details.

**Required correction.** Map not-found wording to No Data. Map other nested ERROR text to ProviderFailed.

### ULIP-04 and ULIP-11 — E-Way Bill dates applied without status checks

**Original implementation.** After any successful lookup, the UI applied bill date and valid-upto immediately and hid the result row. `EwaybillLookupService` already computed `is_active`, but the UI ignored it. The documented success sample is dated 2017, so that bill is expired relative to 2026.

**Consequence.** A cancelled, discarded, or expired bill could fill operational dates. The operator would not see status, HSN, or PIN before the dates were written.

**Required correction.** Apply dates only when the bill is active and unexpired. Otherwise keep the bill visible and leave form dates unchanged.

### ULIP-05 — Quick-create hid driving-licence lookup

**Original implementation.** `showDriverLicenceLookup = !isSheet && model.needsDriver && sarathiLookupAvailable`. Party quick-create uses `variant="sheet"`.

**Consequence.** The delivered SARATHI feature was unavailable on the workflow most likely to add a driver during booking.

**Required correction.** Show the same lookup on the sheet when the Driver role is selected and SARATHI is enabled.

### ULIP-06 to ULIP-10 — Validation and incomplete-response gaps

- Impossible DOB values matched the original regex `^\d{4}-(0[1-9]|1[012])-(0[1-9]|[12][0-9]|3[01])$`.
- TGSARATHI treated `DLNumber === ''` as not-found even when `isError` was not `Y`.
- TGSARATHI city came from `PermanentDistrictName` / `TemporaryDistictName`.
- TGSARATHI validation was `^[A-Z0-9]{1,25}$`.
- E-Way Bill server normalization only trimmed ends, while the UI already stripped all spaces.

Each of these could either dispatch a bad request or present an incomplete or misleading result.

### ULIP-12 to ULIP-15 — Verification and submission quality

The incoming test report recorded a failing suite. Driver Master create was not asserted. TGSARATHI lacked the disabled and unauthorized cases already written for the other new APIs. PR #23 had an empty body, so the reviewer had no statement of scope, remaining live-sandbox work, or known failures.

### Items reviewed and not counted as original defects

`UdyamLookupController` validates only `udyam_no` and takes company/branch from the server session. A no-session lookup remains allowed for company create, matching GST when `company_id` is omitted. Posting `company_id` returns 403 from `RejectClientTenantIdentifiers`. The incoming test `udyam lookup rejects a client-supplied company id` is correct.

Incoming `UlipService.php` grew from 1,461 to 2,345 lines, and `Http::` for ULIP remained only in that file. That growth is required by the single-file rule. It is noted under code quality, not as an architecture breach.

## D. Corrections Implemented During Merge

| ID                          | Original Problem                             | Correction Implemented                                                                    | Files Modified                                                                                | Verification                                                                         |
| --------------------------- | -------------------------------------------- | ----------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------ |
| ULIP-01 / ULIP-09           | Weak SARATHI_02 and TGSARATHI validation     | Compact 8–25 rule with at least one letter; shared browser helpers                        | `DlNumberNormalizer.php`, `driving-licence.ts`, `UlipService.php`, `SarathiLookupService.php` | Unit normalizer tests; SARATHI_02 and TGSARATHI validation datasets                  |
| ULIP-02                     | SARATHI_02 ignored a returned licence        | Compare returned number when present; fail closed on mismatch                             | `UlipService.php`, `tests/Support/UlipHttpFake.php`, `UlipSarathiGatewayTest.php`             | `sarathi02 fails when the provider returns a different licence number`               |
| ULIP-03                     | All Udyam ERROR mapped to No Data            | Classify nested text; `Wrong Detail` remains No Data                                      | `UlipService.php`, fake `UDYAM-AP-01-0088888`                                                 | Gateway and lookup tests for not-found vs provider error                             |
| ULIP-04 / ULIP-11           | Cancelled or expired bills auto-applied      | `can_apply_dates` requires active and unexpired; UI shows the bill instead of applying    | `EwaybillLookupService.php`, `ewaybill-lookup.tsx`                                            | Lookup tests for 2017 sample, cancelled `101000609219`, and unexpired `101000609220` |
| ULIP-05                     | Sheet hid licence lookup                     | Show lookup whenever Driver role and SARATHI are available; share `applyDrivingLicence()` | `party-master-form-fields.tsx`                                                                | Party and Driver Master page tests; browser check of driver create                   |
| ULIP-06                     | Impossible DOB accepted                      | `SarathiDate::isIsoDate()` and browser `isIsoDate()`                                      | `SarathiDate.php`, `UlipService.php`, `driving-licence.ts`                                    | `2020-02-31` rejected before dispatch                                                |
| ULIP-07                     | Empty TGSARATHI licence treated as not-found | Return null unless the envelope is a documented not-found                                 | `TgsarathiXml.php`                                                                            | Unit parser test for incomplete XML                                                  |
| ULIP-08                     | District silently used as city               | Warning: confirm city manually                                                            | `SarathiLookupService.php`                                                                    | Telangana lookup still resolves geography; warning added                             |
| ULIP-10                     | Internal EWB spaces not stripped             | Strip all whitespace                                                                      | `EwbNormalizer.php`                                                                           | Unit test `1010 0060 9218`                                                           |
| ULIP-12 / ULIP-13 / ULIP-14 | Test and report gaps                         | Disable SSR in MCA page test; assert Driver Master flags; add TGSARATHI gate tests        | ULIP Pest files, `docs/ULIP_TEST_REPORT.md`                                                   | Feature ULIP 139 passed; Unit ULIP 13 passed                                         |

### Before and after evidence

SARATHI_02 validation, original `ba45d8b2`:

```php
$length = strlen($normalized);

return $length >= 1 && $length <= 25;
```

After `043dd19d`:

```php
if ($compact === null || preg_match('/^(?=.*[A-Z])[A-Z0-9]{8,25}$/', $compact) !== 1) {
    return null;
}
```

Udyam ERROR mapping, original:

```php
if ($status === 'ERROR') {
    return new UlipAdapterResult(
        status: UlipResultStatus::NoData,
        ...
    );
}
```

After:

```php
if ($status === 'ERROR') {
    $text = $this->nestedProviderText($item);
    if (str_contains($text, 'wrong detail') || str_contains($text, 'not found') || str_contains($text, 'no record')) {
        return new UlipAdapterResult(
            status: UlipResultStatus::NoData,
            ...
        );
    }

    return new UlipAdapterResult(
        status: UlipResultStatus::ProviderFailed,
        ...
    );
}
```

E-Way Bill UI, original success path applied dates immediately. After the correction, `can_apply_dates === false` sets the bill, leaves form dates unchanged, and shows “This E-Way Bill is not active” or “This E-Way Bill is expired”.

## E. Enhancements Implemented

These items improve the merged result. They are separate from the defect corrections above.

| ID     | Original Functionality                                                      | Enhancement                                                                                 | Reason                                                            | Benefit                                                                     |
| ------ | --------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------- | ----------------------------------------------------------------- | --------------------------------------------------------------------------- |
| ENH-01 | E-Way lookup returned status, HSN, and PIN, but the panel showed dates only | Result panel now shows status, HSN, and PIN when dates are not applied                      | Operators need the reason a bill was not applied                  | Safer review without changing the Applied-button workflow for valid bills   |
| ENH-02 | Lookup warnings used the same destructive style as hard failures            | Cancelled/expired apply warnings use amber status text                                      | A found but unusable bill is not a transport failure              | Clearer distinction between “not found/error” and “found, do not apply”     |
| ENH-03 | Driver apply logic was inline in the party form                             | Shared `applyDrivingLicence()` for page and sheet                                           | Quick-create and full-page forms must apply the same fields       | One apply path for Driver Master, Party Master, and quick-create            |
| ENH-04 | Date checks were regex-only                                                 | Shared calendar helpers in PHP and TypeScript                                               | Impossible dates should fail the same way in UI and API           | Consistent SARATHI_01 validation                                            |
| ENH-05 | Incoming ULIP HTTP stayed in `UlipService`                                  | No second client was introduced; lookup services remain form mappers                        | Approved architecture already required this                       | Incoming design was preserved rather than replaced                          |
| ENH-06 | Documented EWB sample is expired in 2026                                    | Added unexpired fake bill `101000609220`                                                    | Apply-path coverage should not depend on a 2017 sample            | Tests can prove both “apply” and “do not apply”                             |
| ENH-07 | Routine CI rebuilt and retested the same work in four jobs                  | One Playwright job, one audit pair, slimmer MySQL routine suite, manual regression workflow | Duplicate installs, builds, and browser jobs dominated wall clock | Routine feedback stays focused; full regression remains available on demand |

Architecture simplification did **not** require removing an incoming HTTP adapter, token manager, or per-API gateway. Those were not added. Lookup services were kept because they match `GstinLookupService` and do not call ULIP directly.

## F. Existing Development Branch Issues

These items are **not** attributed to Rohit.

| ID     | Where it already existed                           | What was observed                                                                                                                                                                                            | Action during this merge                                                                                                               |
| ------ | -------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------- |
| DEV-01 | `development` and PR #23 CI                        | `composer audit` failed on `laravel/fortify` v1.43.0 (`PKSA-z1cq-bhzt-f8td`, `PKSA-xnd2-hds3-4npr`). Development run `50820277853` and ULIP run `50840838478` both failed at Composer dependency audit.      | Upgraded Fortify to v1.45.0 in `f94a5f60`. `composer audit --no-dev` then reported no advisories.                                      |
| DEV-02 | `development` run `50820277853`                    | MySQL job failed at `Pest (MySQL — LegacyParity certification suite)`.                                                                                                                                       | Not re-diagnosed as a ULIP defect. Routine MySQL CI no longer runs LegacyParity; that suite remains on the manual regression workflow. |
| DEV-03 | GST lookup UI on `development`                     | `resources/js/components/gst/gstin-lookup.tsx` still posts `company_id` when the prop is present. `RejectClientTenantIdentifiers` rejects client tenant identifiers.                                         | Left unchanged. Out of ULIP merge scope. Incoming Udyam UI does not post `company_id`.                                                 |
| DEV-04 | Local Inertia SSR + `Http::preventStrayRequests()` | `UlipAdminMcaTest` could 500 because the SSR request to `/__inertia_ssr` was treated as a stray request. Incoming SARATHI tests already disabled SSR.                                                        | MCA page test now disables SSR. This was a local test-environment interaction, not a ULIP provider defect.                             |
| DEV-05 | Pre-merge CI layout                                | Last successful `development` run `50763063613` took 20m 34s wall clock. Four jobs reinstalled dependencies; three jobs rebuilt the frontend and reinstalled Playwright. MySQL was the long pole at 20m 31s. | Optimized in `1f70583d`.                                                                                                               |

**Merge interactions.** The incoming branch was based on `df92213d`, before the Party Master Customer-role merge. The merge commit `4ef26d81` kept Customer selectors and the “customers and vendors” copy, and added the ULIP catalogue seed plus demo licence `MH12 20180001234` and E-Way Bill `101000609218`. No textual conflict remained. Those merge-preservation steps are not Rohit defects.

## G. Code Quality Comparison

Measurements were taken from git trees. “Before Integration” is original branch `ba45d8b2`. “After Corrections” is current `development` after the merge, functional corrections, and test additions. Documentation-only edits after those measurements do not change the production counts.

ULIP-related files are paths containing `Ulip`, `ulip`, `Sarathi`, `Ewaybill`, `Udyam`, `Tgsarathi`, or `driving-licence`. Production lines count those files under `app/`, `resources/js/`, `config/`, `database/seeders/`, and `database/migrations/`.

| Metric                                        |                                Before Integration |                                                                               After Corrections |
| --------------------------------------------- | ------------------------------------------------: | ----------------------------------------------------------------------------------------------: |
| ULIP-related files                            |                                                90 |                                                                                              90 |
| ULIP-related production files                 |                                                66 |                                                                                              66 |
| Lines of ULIP-related production code         |                                             9,216 |                                                                                           9,329 |
| `UlipService.php` lines                       |                                             2,345 |                                                                                           2,386 |
| Extra ULIP HTTP clients                       |                                                 0 |                                                                                               0 |
| Redundant classes removed                     |                                                 0 |                                                                                               0 |
| Duplicate lookup-controller context blocks    |          3 incoming controllers plus existing GST |                                                                           Same pattern retained |
| Static analysis errors on current tree        | Not re-run on the original branch in this session |                                                                0 (`vendor/bin/phpstan analyse`) |
| ULIP Pest `test()` declarations               |                                               129 |                                                                                             135 |
| ULIP Feature tests executed after corrections |             Incoming report: 117 passed, 1 failed |                                                                                      139 passed |
| ULIP Unit tests executed after corrections    |          Included in the incoming combined report |                                                                                       13 passed |
| Last successful routine CI wall clock         |                      20m 34s on run `50763063613` | GitHub timing after `1f70583d` is not available until the Product Owner publishes `development` |

The production-line increase is the validation, mismatch, expiry, and warning logic added during correction. File count did not grow. No incoming class was deleted, because the incoming branch had already avoided a second ULIP client.

**CI changes in `1f70583d`**

- Routine workflow keeps Pint, Larastan, full PostgreSQL Pest, frontend check/types/build, one npm audit, and one Composer audit.
- Playwright moved to one job that installs, builds, and runs login smoke, Phase 10 fleet smoke, and Partload workspace smoke once.
- Routine MySQL now runs dialect, TDS, tax, party, financial invariants, financial integrity, concurrency, and fresh seed.
- `.github/workflows/regression.yml` is `workflow_dispatch` only and retains the previous MySQL operational/LegacyParity/OwnFleet slices plus the longer Playwright journeys.

GitHub execution time after this optimization cannot be measured from this workspace, because publishing `development` is reserved for the Product Owner.

## H. Positive Aspects of Development

Rohit completed the requested API set rather than a partial spike.

- Upstream login, token cache, 401 retry, host allowlist, and SOCKS5 proxy stayed inside `UlipService`.
- New public methods `ewaybill01()`, `sarathi01()`, `sarathi02()`, `tgsarathi01()`, and `udyam01()` follow the existing `gst01()` pattern.
- Lookup services, thin controllers, CSRF `fetch`, and feature-visibility flags match the GST integration already on `development`.
- Production customer purposes default off. Catalogue reseeding preserves operator disablement.
- EWAYBILL_01, SARATHI_01, TGSARATHI_01, and UDYAM_01 already compared a returned identifier with the request.
- SARATHI_01 drops biometric fields. TGSARATHI drops masked name, DOB, and mobile values. Udyam drops gender, social category, and employee counts.
- Incoming tests covered success, not-found, HTTP failures, token refresh, validation, disabled catalogue rows, production purpose gates, and audit masking for most of the new APIs.
- Incoming documentation marked live sandbox verification as pending instead of claiming it.
- Demo fixtures were added in `LocalDemoWorkspaceSeeder`, which is the required demo seeder.

Areas that required no functional rewrite: authentication, proxy transport, catalogue authorization structure, GST/MCA coexistence, and the decision to keep XML/JSON parsing next to the other ULIP parsers in `UlipService`.

## I. Developer Feedback & Improvement Areas

This section is written so it can be used directly in a progress discussion.

**Understand the requirement before coding the happy path.**  
SARATHI_02 is the default licence action, yet its validator accepted any short string while SARATHI_01 already had a real licence pattern. Before opening a PR, list the default operator path, the invalid inputs, and the “found but not usable” states. For E-Way Bill, “lookup succeeded” is not the same as “dates may be applied”.

**Implement the business rule, not only the provider call.**  
The branch correctly fetched bills and licences. It did not finish the TruckBill rule that cancelled or expired bills must not silently fill operational dates, or that quick-create must offer the same lookup as the full form. After the adapter works, walk every screen named in the requirement, including sheets and quick-create.

**Keep following the approved architecture.**  
This is the strongest part of the delivery. Do not add a second ULIP client later. Continue to put new upstream calls in `UlipService` and keep form mapping in a lookup service.

**Prefer simple, consistent validation.**  
Use one licence rule for compact SARATHI_02 and TGSARATHI numbers, and one calendar-date helper for DOB. Copying a loose length check is faster to write and more expensive to unwind.

**Treat provider errors as distinct from “no record”.**  
GST already distinguished not-found from other failures. Udyam should have reused that idea. When a specification names one not-found phrase, do not map every `ERROR` to No Data.

**Keep tenant identifiers on the server.**  
The Udyam controller correctly ignored client tenant fields and used the session. Keep doing that. Do not copy the older GST UI habit of posting `company_id`.

**Make incomplete provider payloads fail closed.**  
An empty Telangana `DLNumber` without a not-found envelope is not the same as “no data found”. Incomplete responses should not be rewritten as a successful empty search.

**Match existing UI behaviour.**  
The E-Way Bill control already had an Applied state. Status, expiry, and cancelled bills needed to participate in that state. Warnings for “found but not applied” should not look identical to a transport failure.

**Do not submit a red suite or an empty PR.**  
`docs/ULIP_TEST_REPORT.md` recorded 1 failure. PR #23 had no description. Before requesting review: run the ULIP Pest paths, fix or explicitly isolate unrelated failures, and write the PR body with APIs delivered, screens touched, tests run, and live-sandbox status.

**What to do differently next time**

1. Write the request and response contract, including not-found vs provider-error, before coding the mapper.
2. Add one negative test for each validation rule and each “do not apply” business state.
3. Exercise the default UI path and the quick-create/sheet path.
4. Keep HTTP in `UlipService`; do not invent extra layers, and do not skip the existing ones.
5. Re-run the feature tests after the last code change, then open the PR with evidence.

## J. Final Integration Status

| Item                                              | Status                                                               |
| ------------------------------------------------- | -------------------------------------------------------------------- |
| Merge into local `development`                    | Completed in `4ef26d81c486010816a5024c85cae2cdb2ae0aab`              |
| Original implementation preserved as merge parent | `ba45d8b2115aec3982e0ed38220879f16e3afefd` remains the second parent |
| Functional corrections                            | `043dd19d7c7ae5a52610f198917af37fe11f2a19`                           |
| Fortify audit upgrade                             | `f94a5f6093e23ec773654e43052f1a65d3b66974`                           |
| ULIP test consolidation                           | `e4f8238a03732b640c54b3b5c07f0c3a0f926c14`                           |
| CI optimization                                   | `1f70583d44f01df185e7253ff9e7b93fb9d35b96`                           |
| Technical documentation                           | `274d5c2674a6a9f3fdc8bd1419667d232bbd95b9`                           |
| Developer review report                           | `da8773b95c1c13483d25524a4a6bd66df986b597`                           |
| `main`                                            | Unchanged at `c61fbc6df4ffe2cb93ffe80c1563d9efd34e3a8a`              |
| Source branch `ulip_api_intigration`              | Unchanged                                                            |
| Remote publish                                    | Not performed from this workspace                                    |

**Completed corrections.** ULIP-01 through ULIP-14.

**Completed enhancements.** ENH-01 through ENH-07.

**Pending issues.**

- ULIP-15 remains on the open GitHub PR until the Product Owner publishes or closes it.
- ULIP-16 and ULIP-17 remain low residual items.
- ULIP-18 is accepted as the existing GST controller pattern.
- Live ULIP sandbox verification with real credentials and the whitelisted AWS path is still pending.
- Production customer purposes remain off until authorized.
- Remaining catalogue APIs stayed non-executable at review time. ECHALLAN_01, VAHAN_04, VAHAN_05, and TGVAHAN_01 were implemented later; see [24.md](./24.md). FASTAG_01, FASTAG_02 and TOLL_01 were implemented later; see [ULIP_FASTAG_TOLL_INTEGRATION.md](../ULIP_FASTAG_TOLL_INTEGRATION.md).
- SARATHI_02 mismatch can be proven only when the provider returns a licence number.
- GitHub Actions timing for the optimized workflow is pending publication of `development`.
- Pre-existing GST UI `company_id` posting is unchanged.

**Test results recorded during integration**

- Fortify authentication and password-reset tests: 5 + 5 passed after the lockfile upgrade.
- ULIP Feature parallel: 139 passed, 656 assertions.
- ULIP Unit parallel: 13 passed, 65 assertions.
- Full PostgreSQL Pest parallel, excluding concurrency: 2515 passed, 3 skipped, 27120 assertions (`1037851` ms).
- Financial concurrency group: 19 passed, 136 assertions.
- `npm run check`, `npm run types:check`, `npm run build`, Pint, Larastan (0 errors), `npm audit --audit-level=high`, and `composer audit --no-dev`: passed locally.
- GitHub Actions: not re-run from this workspace. Optimized workflow timing remains pending Product Owner publication.
- Playwright CLI: not executed locally in this delivery, so the local demo database was not refreshed. Critical smoke remains a GitHub `playwright` job after publication.

**Local browser QA**

Login as the demo owner and enter Demo Logistics Alpha / Mumbai HO.

- Driver create showed the Driving licence section. A short value kept Verify disabled. A valid licence enabled Verify. Choosing date-of-birth verification required a real calendar date; `2020-02-31` was not accepted.
- Party create with the Driver role showed licence lookup, Udyam, and GST fetch.
- Add Driver on bilty create showed Licence number, Verify, date of birth, and Telangana.
- Bilty create enabled Fetch for spaced E-Way Bill `1010 0060 9218`.
- Company create showed Udyam Fetch. A valid Udyam number enabled Fetch.
- Live SARATHI, E-Way Bill, and Udyam fetches returned “Unable to connect to ULIP through the configured proxy. Please verify that the SSH tunnel is running.” Form dates and company fields were left unchanged.
- Cancelled or expired E-Way Bill apply gating was not live-verified because the proxy path was down. Pest covers that JSON contract with faked HTTP.

**Known limitations.** Automated tests fake ULIP HTTP. They are not live provider certification. Public ULIPDocs pages confirmed the API names and purposes; full official PDF bodies were not available in this review. The local ULIP catalogue was empty until `UlipApiCatalogueSeeder` was run for browser QA; that seed is local data, not a git change.

**Final integration readiness.** The original branch is merged locally, the identified high-severity lookup defects are corrected, the single-file calling architecture is intact, and the developer review is recorded here. Local `development` is ready for Product Owner publication. This workspace does not push.
