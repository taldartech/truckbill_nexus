# Razorpay Credential-Driven Integration

**Status:** Implemented (local)  
**Baseline HEAD before change:** `e4bd2541`  
**Authorization:** Product Owner directive — unify Razorpay to one credential-driven gateway; remove application-level Test/Live credential differentiation.

## Architecture

TruckBill retains a single application gateway: `razorpay`, plus independent `direct_payment`.

| Control              | Behaviour                                                                                |
| -------------------- | ---------------------------------------------------------------------------------------- |
| Enable Razorpay      | Administration Yes/No (`payment_gateway_configs.is_enabled` or `RAZORPAY_ENABLED`)       |
| Credentials          | Key ID, Key Secret, Webhook Secret (DB encrypted preferred; env fallback per deployment) |
| Provider environment | Determined by Razorpay from the configured API keys — **not** by app prefix checks       |
| Fail-closed          | Disabled or incomplete credentials → `DisabledPaymentGateway`                            |
| Direct Payment       | Unaffected by Razorpay enablement                                                        |

## Removed restrictions

- `rzp_test_` / `rzp_live_` Key ID prefix authorization checks
- Hardcoded `isLiveProductionAuthorized(): false` / PO-P3-PAY-PROD runtime gate for credential type selection
- Separate Test Mode / Live Mode selectors and duplicate credential stores
- Fake / Razorpay Test Mode application gateways (remain unavailable)

## Preserved security

Order identity, payment identity, checkout/webhook signature verification, amount/currency checks, capture status, company ownership, quote validity, duplicate callback prevention, atomic subscription activation, and credential-fingerprint protection on pending orders after credential rotation.

## Administration

Route: `/admin/payment-gateway/razorpay`

- Enable Razorpay, Key ID, Key Secret, Webhook Secret (masked when set)
- Configuration status, connection status (optional non-chargeable probe), webhook endpoint URL
- Secrets never appear in Inertia props or audit payloads

## Remaining external dependencies

Merchant onboarding, Razorpay Dashboard webhook configuration, and live settlement verification require genuine merchant evidence outside this codebase change. Do not claim production settlement certification without that evidence.
