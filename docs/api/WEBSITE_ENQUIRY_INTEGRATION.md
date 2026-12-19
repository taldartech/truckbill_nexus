# Website Enquiry Integration

This document is for a developer integrating an external website with TruckBill so visitor freight enquiries are recorded in TruckBill.

It describes the **existing** operational enquiry intake API. It does not invent endpoints, fields, or behaviour.

TruckBill also has a separate CRM marketing-lead endpoint (`POST /api/v1/public/leads`). That endpoint records CRM leads. It does **not** create operational freight enquiries. Use the enquiry API in this document for website freight enquiry forms.

---

## 1. API details

| Item             | Value                                                                                                                                                                    |
| ---------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Base URL         | TruckBill application origin, for example `https://truckbill.example.com`. Local default is `http://localhost:8000`. Use the base URL issued for the target environment. |
| Primary endpoint | `POST /api/v1/enquiries`                                                                                                                                                 |
| Alias endpoint   | `POST /webhooks/enquiries`                                                                                                                                               |
| Full URL         | `{BASE_URL}/api/v1/enquiries`                                                                                                                                            |
| HTTP method      | `POST` only                                                                                                                                                              |
| Content type     | `application/json`                                                                                                                                                       |
| Response type    | `application/json`                                                                                                                                                       |
| Session login    | Not required                                                                                                                                                             |
| CSRF             | Not required on these two exact paths                                                                                                                                    |
| Transport        | HTTPS outside local development                                                                                                                                          |

`POST /api/v1/enquiries` and `POST /webhooks/enquiries` share the same authentication, validation, persistence, and response contract.

### Required headers

| Header                                             | Required    | Notes                                                                                                                            |
| -------------------------------------------------- | ----------- | -------------------------------------------------------------------------------------------------------------------------------- |
| `Authorization` **or** `X-TruckBill-Webhook-Token` | Yes         | See authentication below                                                                                                         |
| `Content-Type`                                     | Recommended | Send `application/json`. Multipart is rejected. A non-empty type that is not JSON is rejected.                                   |
| `Idempotency-Key`                                  | Yes         | Stable unique key for one visitor submission. UUID recommended.                                                                  |
| `X-TruckBill-Timestamp`                            | Yes         | Current Unix time in **seconds**, UTC, digits only. Default freshness window is **300 seconds**.                                 |
| `X-TruckBill-Nonce`                                | Yes         | Opaque string, maximum **128** characters. Unique per company while the nonce is retained. Default nonce TTL is **600 seconds**. |
| `Accept`                                           | Recommended | `application/json`                                                                                                               |

### Authentication

Authentication is a **company-scoped bearer token**. TruckBill resolves the company only from that token. There is no user login and no extra permission header.

Send the token in either header:

```http
Authorization: Bearer tb_enq_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
```

or

```http
X-TruckBill-Webhook-Token: tb_enq_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
```

Rules:

- Tokens are issued by TruckBill for one company. The plaintext token is shown once at issue time.
- Tokens are stored hashed. Responses never include the token.
- Missing, invalid, revoked, or expired tokens return **401**.
- An inactive company returns **401**.
- Tokens in the query string (`?token=` or `?access_token=`) are rejected with **401**.
- The website must obtain the token from the TruckBill operator out of band. This document does not include real credentials.

The company must have the Enquiries capability enabled. If it does not, intake currently fails as an unexpected server error (**500**) rather than a dedicated capability error.

### Company and branch context

- **Company** comes only from the verified token. Do not send `company_id`, `branch_id`, or `owner_id`.
- **Branch** is optional and is **not** taken from the request body. If the issued credential has an active receiving branch configured in TruckBill, the enquiry is recorded against that branch. If that branch is missing, deactivated, or deleted, or if no receiving branch is configured, `branch_id` is `null` and the enquiry is unassigned until a TruckBill operator assigns it.
- Client-supplied tenant identifiers are rejected with **403**. Forbidden body keys: `company_id`, `branch_id`, `owner_id`, `created_by_user_id`, `assigned_user_id`. Forbidden query/body keys also include `company_id`, `branch_id`, `owner_id`. Forbidden headers: `X-Company-Id`, `X-Branch-Id`, `X-Owner-Id`, `X-Tenant-Id`.

---

## 2. Request parameters

Send a JSON object. Unknown extra fields are not stored as enquiry attributes, but they **do** participate in the idempotency fingerprint. Keep the payload stable for retries.

### Top-level fields

| Field                   | Data Type        | Required    | Validation                                                                                                                                                                                                                        | Example                                  |
| ----------------------- | ---------------- | ----------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------- |
| `external_reference`    | string           | Yes         | Non-empty after trim. Maximum 128 characters. Unique per company. This is the durable website enquiry ID.                                                                                                                         | `"site-lead-2026-0001"`                  |
| `customer_name`         | string           | Conditional | Required unless `business_name` is present. Used as the external customer/business name.                                                                                                                                          | `"Acme Traders"`                         |
| `business_name`         | string           | Conditional | Required unless `customer_name` is present. If both are sent, `business_name` is preferred for the stored business name.                                                                                                          | `"Acme Traders Pvt Ltd"`                 |
| `contact_person_name`   | string           | No          | Optional contact person.                                                                                                                                                                                                          | `"Priya Shah"`                           |
| `customer_phone`        | string           | No          | Alias of `contact_number`. Indian mobile: optional `+91`/`91` prefix and separators are stripped; result must be 10 digits starting 6–9.                                                                                          | `"9876543210"`                           |
| `contact_number`        | string           | No          | Same mobile rules as `customer_phone`. If both are sent, `contact_number` is used.                                                                                                                                                | `"+91 98765 43210"`                      |
| `customer_email`        | string           | No          | Alias of `email`. Must be a valid email when present.                                                                                                                                                                             | `"ops@example.com"`                      |
| `email`                 | string           | No          | Same email rules as `customer_email`. If both are sent, `email` is used.                                                                                                                                                          | `"ops@example.com"`                      |
| `pickup_location`       | string           | Conditional | Legacy origin label. Required unless origin can be resolved from `from_state` / `from_city` or `from_state_id` / `from_city_id`.                                                                                                  | `"Pune"`                                 |
| `delivery_location`     | string           | Conditional | Legacy destination label. Required unless destination can be resolved from `to_state` / `to_city` or `to_state_id` / `to_city_id`.                                                                                                | `"Mumbai"`                               |
| `from_state`            | string           | No          | Active India state name or state code, exact match ignoring case. Unmatched text is kept as pending master resolution.                                                                                                            | `"Maharashtra"`                          |
| `from_city`             | string           | No          | City name in the resolved origin state. Matching is case-insensitive, then normalised prefix. Unmatched text is kept as pending resolution.                                                                                       | `"Pune"`                                 |
| `from_state_id`         | string (UUID)    | No          | Active TruckBill state ID. Must be sent with `from_city_id` to resolve a master pair.                                                                                                                                             | `"11111111-1111-4111-8111-111111111111"` |
| `from_city_id`          | string (UUID)    | No          | Active TruckBill city ID belonging to `from_state_id`.                                                                                                                                                                            | `"22222222-2222-4222-8222-222222222222"` |
| `to_state`              | string           | No          | Active destination state name.                                                                                                                                                                                                    | `"Maharashtra"`                          |
| `to_city`               | string           | No          | Active destination city name.                                                                                                                                                                                                     | `"Mumbai"`                               |
| `to_state_id`           | string (UUID)    | No          | Active destination state ID.                                                                                                                                                                                                      | `"11111111-1111-4111-8111-111111111111"` |
| `to_city_id`            | string (UUID)    | No          | Active destination city ID.                                                                                                                                                                                                       | `"33333333-3333-4333-8333-333333333333"` |
| `vehicle_type_id`       | string (UUID)    | No          | Active Owner catalogue Truck Type ID for the token company. A UUID that is not an active Truck Type for this company returns 422. A non-UUID value is ignored.                                                                    | `"44444444-4444-4444-8444-444444444444"` |
| `vehicle_type`          | string           | No          | Truck type name or code. Used when `vehicle_type_id` is absent or not a UUID. Matching is case-insensitive against catalogue name or code. A unique match is stored. Unmatched or ambiguous text is stored as pending resolution. | `"Tata 407"`                             |
| `vehicle_type_code`     | string           | No          | Alias used when `vehicle_type` is absent. Same matching rules.                                                                                                                                                                    | `"TATA407"`                              |
| `vehicle_quantity`      | integer          | No          | Integer `>= 1`. Defaults to `1` when omitted.                                                                                                                                                                                     | `1`                                      |
| `vehicle_types`         | array            | Forbidden   | Arrays are rejected. Exactly one vehicle type is allowed.                                                                                                                                                                         | —                                        |
| `expected_loading_date` | string           | No          | Parseable date. Stored as `YYYY-MM-DD`.                                                                                                                                                                                           | `"2026-12-21"`                           |
| `pickup_date`           | string           | No          | Alias of `expected_loading_date`. If both are sent, `pickup_date` is used.                                                                                                                                                        | `"2026-12-21"`                           |
| `instructions`          | string           | No          | Free-text instructions.                                                                                                                                                                                                           | `"Call before arrival"`                  |
| `remarks`               | string           | No          | Alias of `instructions`. If present, used first.                                                                                                                                                                                  | `"Call before arrival"`                  |
| `notes`                 | string           | No          | Alias of `instructions` when `remarks` is absent.                                                                                                                                                                                 | `"Call before arrival"`                  |
| `special_requirements`  | string           | No          | Extra handling notes.                                                                                                                                                                                                             | `"Tarpaulin covered"`                    |
| `goods`                 | array of objects | Conditional | Preferred goods shape. At least one row. Each row needs a goods type or description.                                                                                                                                              | See below                                |
| `goods_type`            | string           | No          | Compact alternative when `goods` is omitted. Goods type name, code, or UUID. Unique matches are stored. Unmatched text is stored as pending resolution and as the goods description.                                              | `"General Goods"`                        |
| `goods_type_id`         | string (UUID)    | No          | Compact alternative goods type ID. A UUID that is not an active Goods Type for this company returns 422.                                                                                                                          | `"55555555-5555-4555-8555-555555555555"` |
| `weight_mt`             | number/string    | Conditional | Required when `goods` is omitted. Weight in metric tonnes. Must be positive. Converted to kilograms for storage (`10` MT is stored as `10000.000` kg).                                                                            | `"10"`                                   |

### `goods[]` row fields

| Field               | Data Type     | Required    | Validation                                                                                                                                                                           | Example                                  |
| ------------------- | ------------- | ----------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ---------------------------------------- |
| `goods_type_id`     | string (UUID) | Conditional | Active Owner catalogue Goods Type ID. Invalid IDs return 422.                                                                                                                        | `"55555555-5555-4555-8555-555555555555"` |
| `goods_type_code`   | string        | Conditional | Goods type name or code. Used when `goods_type_id` is absent. A unique catalogue match is stored. Unmatched text is not stored as a type ID; the row then needs `goods_description`. | `"GEN"`                                  |
| `goods_description` | string        | Conditional | Required when the row has no resolvable goods type.                                                                                                                                  | `"Steel coils"`                          |
| `actual_weight`     | number        | No          | Stored as submitted on `goods[]` rows. Existing tests send kilogram-scale values such as `200` or `10000`.                                                                           | `10000`                                  |
| `charged_weight`    | number        | No          | Stored as submitted. If omitted, TruckBill copies `actual_weight`.                                                                                                                   | `10000`                                  |
| `package_type_id`   | string        | No          | Accepted in JSON by current clients, but website goods normalisation currently does **not** persist package type.                                                                    | `"66666666-6666-4666-8666-666666666666"` |
| `package_type_code` | string        | No          | Same limitation as `package_type_id`.                                                                                                                                                | `"BAG"`                                  |
| `package_count`     | number        | No          | Same limitation: currently not persisted on website goods rows.                                                                                                                      | `20`                                     |

Use either the `goods` array **or** the compact `goods_type` / `goods_type_id` + `weight_mt` shape. If `goods` is present and non-empty, TruckBill uses `goods` and ignores the compact goods fields.

### Source, website, campaign, and UTM parameters

The API does **not** accept source, website ID, campaign, or UTM fields.

- Enquiry `source` is always stored as `website`.
- `utm_source`, `utm_medium`, `utm_campaign`, `campaign`, and similar marketing fields are not part of the enquiry contract.
- Website identity is the company-scoped token, plus the website’s own `external_reference`.
- Put campaign or landing-page context into `instructions` / `remarks` only if the TruckBill operator agrees. Those values are stored as free text, not as structured UTM data.

### Customer matching

TruckBill does **not** create Party Master records from the website payload.

It links an existing Customer party only when exactly one active Customer matches, in this order:

1. mobile number
2. email
3. business/customer name

If there is no unique match, `customer_party_id` is `null` and the submitted contact details are retained for later operator resolution.

Matching uses company-level Customer parties when the enquiry is unassigned. When the credential has a receiving branch, matching uses Customers visible in that branch.

Catalogue and geography IDs/names must come from the TruckBill company. This API does not provide a public catalogue or geography lookup.

---

## 3. Sample request and responses

All values below are synthetic.

### Complete sample JSON request

```json
{
    "external_reference": "site-lead-2026-0001",
    "customer_name": "Acme Traders",
    "business_name": "Acme Traders Pvt Ltd",
    "contact_person_name": "Priya Shah",
    "customer_phone": "9876543210",
    "customer_email": "ops@example.com",
    "pickup_location": "Pune",
    "delivery_location": "Mumbai",
    "from_state": "Maharashtra",
    "from_city": "Pune",
    "to_state": "Maharashtra",
    "to_city": "Mumbai",
    "vehicle_type_id": "44444444-4444-4444-8444-444444444444",
    "vehicle_quantity": 1,
    "expected_loading_date": "2026-12-21",
    "instructions": "Call before arrival",
    "special_requirements": "Tarpaulin covered",
    "goods": [
        {
            "goods_type_id": "55555555-5555-4555-8555-555555555555",
            "goods_description": "Steel coils",
            "actual_weight": 10000,
            "charged_weight": 10000
        }
    ]
}
```

Replace the UUID examples with IDs supplied by the TruckBill operator.

### Successful create — `201 Created`

Returned when this request creates a new enquiry.

```json
{
    "data": {
        "id": "77777777-7777-4777-8777-777777777777",
        "enquiry_number": "1",
        "source": "website",
        "status": "new",
        "branch_id": null,
        "customer_party_id": null,
        "external_reference": "site-lead-2026-0001",
        "pickup_location": "Pune, Maharashtra",
        "delivery_location": "Mumbai, Maharashtra",
        "vehicle_quantity": 1,
        "special_requirements": "Tarpaulin covered",
        "received_at": "2026-12-19T10:15:30+00:00",
        "goods": [
            {
                "position": 1,
                "goods_description": "Steel coils",
                "package_count": null,
                "actual_weight": "10000.000",
                "charged_weight": "10000.000"
            }
        ]
    },
    "meta": {
        "created": true,
        "idempotent_replay": false
    }
}
```

`enquiry_number` is the company-allocated enquiry number, returned as a string. `branch_id` is a UUID when the credential has an active receiving branch. `customer_party_id` is a UUID when an existing Customer party uniquely matches.

When origin and destination resolve to TruckBill state/city masters, `pickup_location` and `delivery_location` are stored as `"City, State"`. When only `pickup_location` / `delivery_location` text is used, that submitted text is stored unchanged. The sample response below assumes the submitted Maharashtra / Pune / Mumbai names resolved to masters.

### Successful duplicate / replay — `200 OK`

Returned when:

- the same `Idempotency-Key` is retried with the same payload, or
- a new key is used with the same `external_reference` and the same semantic payload.

```json
{
    "data": {
        "id": "77777777-7777-4777-8777-777777777777",
        "enquiry_number": "1",
        "source": "website",
        "status": "new",
        "branch_id": null,
        "customer_party_id": null,
        "external_reference": "site-lead-2026-0001",
        "pickup_location": "Pune, Maharashtra",
        "delivery_location": "Mumbai, Maharashtra",
        "vehicle_quantity": 1,
        "special_requirements": "Tarpaulin covered",
        "received_at": "2026-12-19T10:15:30+00:00",
        "goods": [
            {
                "position": 1,
                "goods_description": "Steel coils",
                "package_count": null,
                "actual_weight": "10000.000",
                "charged_weight": "10000.000"
            }
        ]
    },
    "meta": {
        "created": false,
        "idempotent_replay": true
    }
}
```

The sample above is an idempotency-key replay (`meta.idempotent_replay` is `true`). A new idempotency key with the same `external_reference` and the same semantic payload also returns **200**, with `meta.created` `false` and `meta.idempotent_replay` `false`.

### Validation failure — `422 Unprocessable Entity`

```json
{
    "message": "The given data was invalid.",
    "errors": {
        "external_reference": ["External reference is required."]
    }
}
```

Other common 422 causes:

- missing `Idempotency-Key`
- empty JSON body
- `Content-Type` is not JSON
- multipart body
- body larger than 65536 bytes
- invalid email or mobile number
- empty `goods` array when compact goods fields are also missing
- a UUID `vehicle_type_id` or `goods_type_id` that is not an active catalogue item for the company
- `vehicle_quantity` less than 1
- missing origin or destination

### Authentication failure — `401 Unauthorized`

Missing token:

```json
{
    "message": "Missing webhook credentials."
}
```

Invalid, revoked, or expired token:

```json
{
    "message": "Invalid webhook credentials."
}
```

Inactive company:

```json
{
    "message": "Company is not active."
}
```

Query-string token:

```json
{
    "message": "Webhook tokens must not be supplied in the query string."
}
```

### Tenant identifier rejection — `403 Forbidden`

```json
{
    "message": "Client-supplied tenant identifiers are not permitted."
}
```

### Duplicate / conflict responses — `409 Conflict`

Same `external_reference` with a different payload:

```json
{
    "message": "External reference already exists for this company with a different payload."
}
```

Same `Idempotency-Key` with a different payload:

```json
{
    "message": "Idempotency key reused with a conflicting request fingerprint."
}
```

Stale or missing timestamp, missing/oversized/reused nonce:

```json
{
    "message": "Request timestamp is outside the accepted freshness window."
}
```

```json
{
    "message": "Replay detected: nonce already used."
}
```

Concurrent in-flight request with the same idempotency key:

```json
{
    "message": "Idempotent operation is already in progress."
}
```

A same-reference, same-payload duplicate is **not** a 409. It returns **200** with the existing enquiry.

### Rate limit — `429 Too Many Requests`

Default limit: **60 requests per minute**, keyed by client IP plus the first 24 characters of the `Authorization` header. Requests that authenticate only with `X-TruckBill-Webhook-Token` share the empty Authorization prefix for that IP. The limiter counts attempts, including failed ones.

```json
{
    "message": "Too many requests.",
    "retry_after": 42
}
```

The response also includes a `Retry-After` header.

### Unexpected failure — `500 Internal Server Error`

```json
{
    "message": "Unable to process enquiry webhook."
}
```

The 500 body does not include tokens or stack traces.

---

## 4. Integration examples

Keep the token in server environment variables. Never put it in browser JavaScript, mobile apps, or public HTML.

Suggested website environment variables:

```bash
TRUCKBILL_BASE_URL=https://truckbill.example.com
TRUCKBILL_ENQUIRY_TOKEN=tb_enq_replace_with_issued_token
```

### cURL

```bash
TIMESTAMP="$(date -u +%s)"
IDEMPOTENCY_KEY="9f1c0a2e-1111-4222-8333-444455556666"
NONCE="7b2e9c1a-aaaa-4bbb-8ccc-ddddeeeeffff"

curl --request POST "${TRUCKBILL_BASE_URL}/api/v1/enquiries" \
  --header "Authorization: Bearer ${TRUCKBILL_ENQUIRY_TOKEN}" \
  --header "Accept: application/json" \
  --header "Content-Type: application/json" \
  --header "Idempotency-Key: ${IDEMPOTENCY_KEY}" \
  --header "X-TruckBill-Timestamp: ${TIMESTAMP}" \
  --header "X-TruckBill-Nonce: ${NONCE}" \
  --data '{
    "external_reference": "site-lead-2026-0001",
    "customer_name": "Acme Traders",
    "customer_phone": "9876543210",
    "customer_email": "ops@example.com",
    "pickup_location": "Pune",
    "delivery_location": "Mumbai",
    "vehicle_type_id": "44444444-4444-4444-8444-444444444444",
    "vehicle_quantity": 1,
    "expected_loading_date": "2026-12-21",
    "instructions": "Call before arrival",
    "goods": [
      {
        "goods_type_id": "55555555-5555-4555-8555-555555555555",
        "goods_description": "Steel coils",
        "actual_weight": 10000
      }
    ]
  }'
```

### PHP

```php
<?php

declare(strict_types=1);

$baseUrl = rtrim((string) getenv('TRUCKBILL_BASE_URL'), '/');
$token = (string) getenv('TRUCKBILL_ENQUIRY_TOKEN');

$payload = [
    'external_reference' => 'site-lead-2026-0001',
    'customer_name' => 'Acme Traders',
    'customer_phone' => '9876543210',
    'customer_email' => 'ops@example.com',
    'pickup_location' => 'Pune',
    'delivery_location' => 'Mumbai',
    'vehicle_type_id' => '44444444-4444-4444-8444-444444444444',
    'vehicle_quantity' => 1,
    'expected_loading_date' => '2026-12-21',
    'instructions' => 'Call before arrival',
    'goods' => [
        [
            'goods_type_id' => '55555555-5555-4555-8555-555555555555',
            'goods_description' => 'Steel coils',
            'actual_weight' => 10000,
        ],
    ],
];

$body = json_encode($payload, JSON_THROW_ON_ERROR);
$headers = [
    'Authorization: Bearer '.$token,
    'Accept: application/json',
    'Content-Type: application/json',
    'Idempotency-Key: site-lead-2026-0001',
    'X-TruckBill-Timestamp: '.(string) time(),
    'X-TruckBill-Nonce: '.bin2hex(random_bytes(16)),
];

$ch = curl_init($baseUrl.'/api/v1/enquiries');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => $headers,
    CURLOPT_POSTFIELDS => $body,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 20,
]);

$raw = curl_exec($ch);
$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$error = curl_error($ch);
curl_close($ch);

if ($raw === false) {
    throw new RuntimeException('TruckBill enquiry request failed: '.$error);
}

$response = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

if ($status !== 201 && $status !== 200) {
    throw new RuntimeException('TruckBill enquiry rejected with HTTP '.$status.': '.($response['message'] ?? $raw));
}

// $response['data']['enquiry_number'] can be stored against the website submission.
```

### Laravel HTTP Client

```php
<?php

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

$payload = [
    'external_reference' => 'site-lead-2026-0001',
    'customer_name' => 'Acme Traders',
    'customer_phone' => '9876543210',
    'customer_email' => 'ops@example.com',
    'pickup_location' => 'Pune',
    'delivery_location' => 'Mumbai',
    'vehicle_type_id' => '44444444-4444-4444-8444-444444444444',
    'vehicle_quantity' => 1,
    'expected_loading_date' => '2026-12-21',
    'instructions' => 'Call before arrival',
    'goods' => [
        [
            'goods_type_id' => '55555555-5555-4555-8555-555555555555',
            'goods_description' => 'Steel coils',
            'actual_weight' => 10000,
        ],
    ],
];

$response = Http::baseUrl(rtrim((string) config('services.truckbill.base_url'), '/'))
    ->acceptJson()
    ->asJson()
    ->timeout(20)
    ->withToken((string) config('services.truckbill.enquiry_token'))
    ->withHeaders([
        'Idempotency-Key' => 'site-lead-2026-0001',
        'X-TruckBill-Timestamp' => (string) now()->utc()->timestamp,
        'X-TruckBill-Nonce' => (string) Str::uuid(),
    ])
    ->post('/api/v1/enquiries', $payload);

if (! in_array($response->status(), [200, 201], true)) {
    throw new RuntimeException(
        'TruckBill enquiry rejected with HTTP '.$response->status().': '.$response->json('message')
    );
}

$enquiryNumber = $response->json('data.enquiry_number');
```

On the Laravel website, store `TRUCKBILL_BASE_URL` and `TRUCKBILL_ENQUIRY_TOKEN` in `.env` and map them in `config/services.php`. Do not commit the token.

### JavaScript Fetch API (server-side only)

Use this in a Node.js backend, serverless function, or other server process. Do **not** run it in browser JavaScript.

```javascript
import { randomUUID } from 'node:crypto';

const baseUrl = process.env.TRUCKBILL_BASE_URL.replace(/\/$/, '');
const token = process.env.TRUCKBILL_ENQUIRY_TOKEN;

const payload = {
    external_reference: 'site-lead-2026-0001',
    customer_name: 'Acme Traders',
    customer_phone: '9876543210',
    customer_email: 'ops@example.com',
    pickup_location: 'Pune',
    delivery_location: 'Mumbai',
    vehicle_type_id: '44444444-4444-4444-8444-444444444444',
    vehicle_quantity: 1,
    expected_loading_date: '2026-12-21',
    instructions: 'Call before arrival',
    goods: [
        {
            goods_type_id: '55555555-5555-4555-8555-555555555555',
            goods_description: 'Steel coils',
            actual_weight: 10000,
        },
    ],
};

const controller = new AbortController();
const timeout = setTimeout(() => controller.abort(), 20000);

const response = await fetch(`${baseUrl}/api/v1/enquiries`, {
    method: 'POST',
    headers: {
        Authorization: `Bearer ${token}`,
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'Idempotency-Key': 'site-lead-2026-0001',
        'X-TruckBill-Timestamp': String(Math.floor(Date.now() / 1000)),
        'X-TruckBill-Nonce': randomUUID(),
    },
    body: JSON.stringify(payload),
    signal: controller.signal,
});

clearTimeout(timeout);

const body = await response.json();

if (response.status !== 200 && response.status !== 201) {
    throw new Error(
        `TruckBill enquiry rejected with HTTP ${response.status}: ${body.message ?? 'unknown error'}`,
    );
}

// body.data.enquiry_number is the TruckBill enquiry number.
```

---

## 5. Recommended workflow

1. A visitor submits the enquiry form on the external website.
2. The website **backend** validates the submitted data: required contact and route fields, mobile/email format, and a stable website enquiry ID.
3. The website backend sends `POST {BASE_URL}/api/v1/enquiries` with the company token and required headers.
4. TruckBill authenticates the token, validates the payload, and records the enquiry as `source=website`, `status=new`.
5. The website shows success only after TruckBill returns `200` or `201`. On failure, it shows a generic error and keeps the original `external_reference` / `Idempotency-Key` for retry.

API credentials must remain on the external website backend. They must never be exposed to frontend JavaScript or website visitors.

Recommended website-side identifiers:

- `external_reference`: the website’s durable enquiry ID, unique per TruckBill company.
- `Idempotency-Key`: the same value as `external_reference`, or another stable key stored with that submission.

---

## 6. Duplicate enquiries, retries, and limits

### Duplicate enquiries

TruckBill uses two layers:

1. **`Idempotency-Key`**, retained for **72 hours** by default. Same key + same payload returns the original result. Same key + different payload returns **409**.
2. **`external_reference`**, durable per company. Same reference + same semantic payload returns the existing enquiry with **200**. Same reference + different payload returns **409**.

Different companies may reuse the same `external_reference` string independently. Different idempotency keys cannot create a second enquiry for the same company reference.

Retries must not change payload fields after a successful create.

### Request timeouts

TruckBill does not publish a dedicated enquiry-intake timeout. Use a finite client timeout, for example 15–20 seconds.

If the website times out or the connection drops:

1. Retry with the **same** `Idempotency-Key` and **same** payload.
2. Send a **fresh** `X-TruckBill-Timestamp`. The freshness check still applies on retries.
3. If the first attempt already succeeded, TruckBill returns **200** and does not create a second enquiry.
4. If the first attempt never consumed a nonce, send a new `X-TruckBill-Nonce`. Reusing a consumed nonce with a **new** idempotency key returns **409**.
5. Payload validation consumes the nonce. After a **422** caused by payload validation, retry with a **new** nonce. If the payload itself changed, also use a **new** `Idempotency-Key`.

### Rate limiting

Default: 60 requests per minute per IP plus the first 24 characters of the `Authorization` header. On **429**, wait for `Retry-After` / `retry_after` before retrying.

### Retry handling

| Response                                           | Website action                                                                                                                                      |
| -------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------- |
| `201`                                              | Success. Store `data.id` and `data.enquiry_number`.                                                                                                 |
| `200`                                              | Success. Treat as the existing enquiry.                                                                                                             |
| `401`                                              | Stop. Check token, company status, and header placement.                                                                                            |
| `403`                                              | Stop. Remove tenant identifiers from body, query, and headers.                                                                                      |
| `409` conflict on reference or idempotency payload | Stop automatic retry. Keep the original reference and investigate.                                                                                  |
| `409` timestamp / nonce                            | Retry with a fresh timestamp and, when needed, a new nonce. Keep the same idempotency key if retrying the same submission.                          |
| `409` in progress                                  | Wait briefly and retry the same key and payload.                                                                                                    |
| `422`                                              | Fix the payload. After payload validation, retry with a new nonce. If the payload changed, use a new idempotency key.                               |
| `429`                                              | Back off, then retry.                                                                                                                               |
| `500` or network timeout                           | Retry with the same idempotency key and unchanged payload, a fresh timestamp, and a new nonce if the previous nonce may already have been consumed. |

### Enquiry source identification

Every successful intake from this API is stored with `source = website`. The website cannot set `source` or `status`.

### Limitations

- This API creates operational freight enquiries only. It does not create CRM marketing leads.
- There is no public endpoint in this contract for listing TruckBill catalogue IDs, states, or cities.
- Browser-side calls are not supported as an integration method. The token would leak, this is a server-to-server API, and TruckBill does not enable CORS for these enquiry paths.
- Send `Accept: application/json`. Controller success and mapped errors are JSON. Some abort responses, such as tenant-identifier **403**, are rendered as JSON when the request expects JSON or uses an `/api/*` path.
- Package type and package count on `goods[]` rows are not persisted by current website goods normalisation.
- `goods[]` weights are stored as submitted. The compact `weight_mt` shape is converted from metric tonnes to kilograms.
- Unmatched vehicle, goods, state, or city text may be accepted and stored as pending master resolution rather than rejected.
- Extra JSON fields are not stored, but changing them on retry can cause an idempotency conflict.
- The configured `max_goods_rows` value is **50**, but current website intake does not enforce that maximum in application validation. Keep goods lists small and within the 65536-byte body limit.
- If Enquiries are not enabled for the company, the current API returns **500**.
- TruckBill operators still assign, quote, and convert the enquiry inside TruckBill. This API does not perform those later workflow steps.

---

## 7. Implementation checklist

- Obtain `BASE_URL` and the company enquiry token from the TruckBill operator.
- Store the token only in backend secrets.
- Generate a unique `external_reference` per website submission.
- Send all required headers on every attempt.
- Treat both `200` and `201` as success.
- Retry timeouts with the same idempotency key and an unchanged payload.
- Never send `company_id`, `branch_id`, `owner_id`, `source`, or `status`.
- Never call this API from frontend JavaScript.
