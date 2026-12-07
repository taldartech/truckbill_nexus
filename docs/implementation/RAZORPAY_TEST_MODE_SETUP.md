# Razorpay Test Mode Setup — superseded

> **Deprecation (2026-12-07):** This guide described **Razorpay Test Mode** (`rzp_test_*`) and **`FakePaymentGateway`** fallbacks. Both are **removed** from application runtime. Owner online checkout binds **`DisabledPaymentGateway`** until **PO-P3-PAY-PROD** is formally authorized and **live** `rzp_live_*` credentials are configured. **Verified Direct Payment** (`direct_payment`) is the supported non-Razorpay activation path for Internal Team.  
> Historical certification detail remains in `PHASE_3_BATCH_F_RAZORPAY_CERTIFICATION_REPORT.md` and `PHASE_3_BATCH_E_CERTIFICATION_REPORT.md` for audit only — do not treat Test Mode or fake gateways as current practice.

## Current payment paths

| Path                     | When available                                                                                                               |
| ------------------------ | ---------------------------------------------------------------------------------------------------------------------------- |
| **Direct Payment**       | All environments; Internal CRM record / verify / activate — `CRM_DIRECT_PAYMENT_SUBSCRIPTION_ACTIVATION.md`                  |
| **Live Razorpay**        | **Pending** `PO-P3-PAY-PROD`; requires live keys + webhook secret; test keys rejected                                        |
| **Harness (tests only)** | PHPUnit/Pest may rebind `Tests\Support\Payments\HarnessPaymentGateway` in `APP_ENV=testing` — not selectable in non-test app |

## Environment (when live Razorpay is authorized)

```dotenv
RAZORPAY_KEY_ID=rzp_live_...
RAZORPAY_KEY_SECRET=...
RAZORPAY_WEBHOOK_SECRET=...
```

Never commit secrets. Never paste secrets into chat or documentation.

## Webhook endpoint (live, when authorized)

`POST {APP_URL}/webhooks/razorpay` — subscribe at minimum: `payment.captured`, `payment.failed`.

Until PO-P3-PAY-PROD approval, do not expect Owner Panel online checkout to succeed; use Direct Payment for entitlement activation in non-production and production alike.
