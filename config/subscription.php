<?php

/**
 * Confirmed subscription commercial defaults (Rules §15).
 * Entitlement action matrices remain Pending (AUD-CON-006).
 * Payments: PO-P3-PAY-TEST approved (official Razorpay PHP SDK); PO-P3-PAY-PROD Pending.
 *
 * Razorpay env (exactly three):
 * - RAZORPAY_KEY_ID
 * - RAZORPAY_KEY_SECRET
 * - RAZORPAY_WEBHOOK_SECRET
 *
 * Gateway selection is automatic from APP_ENV + credentials:
 * - testing → FakePaymentGateway (automated test harness)
 * - local → Razorpay Test Mode when complete rzp_test_* credentials exist, FakePaymentGateway only when SUBSCRIPTION_ALLOW_FAKE_GATEWAY=true, else DisabledPaymentGateway
 * - staging → Razorpay Test Mode when complete rzp_test_* credentials exist, else DisabledPaymentGateway
 * - production → DisabledPaymentGateway until PO-P3-PAY-PROD is authorized and implemented
 */
return [
    'timezone' => env('SUBSCRIPTION_TIMEZONE', 'UTC'),

    'trial' => [
        'days' => (int) env('SUBSCRIPTION_TRIAL_DAYS', 15),
        'include_accounting' => (bool) env('SUBSCRIPTION_TRIAL_INCLUDE_ACCOUNTING', false),
        'reminder_days_before_expiry' => [7, 3, 1],
    ],

    'paid_grace' => [
        'days' => (int) env('SUBSCRIPTION_PAID_GRACE_DAYS', 10),
    ],

    'capacity' => [
        'included_branches' => 2, // includes Head Office
        'seats_per_included_branch' => 3,
        'owner_is_billable_seat' => false,
    ],

    'storage' => [
        'alert_percent' => 80,
        'block_percent' => 100,
        // Display / threshold allocation until catalogue-driven storage entitlements are finalized.
        'default_allocation_bytes' => (int) env('SUBSCRIPTION_STORAGE_BYTES', 5 * 1024 * 1024 * 1024),
    ],

    'quota' => [
        'alert_percent' => 80,
        'block_percent' => 100,
    ],

    'billing' => [
        'currency' => 'INR',
        'default_sac_code' => env('SUBSCRIPTION_SAC_CODE', '998314'),
        'invoice_number_prefix' => env('SUBSCRIPTION_INVOICE_PREFIX', 'TB'),
        // Financial year starts April (India) — configurable.
        'financial_year_start_month' => (int) env('SUBSCRIPTION_FY_START_MONTH', 4),
        // Statutory service-invoice issuance window (GST Section 31(2) / Rule 47: 30 days from supply/payment).
        'statutory_issuance_window_days' => (int) env('SUBSCRIPTION_INVOICE_STATUTORY_DAYS', 30),
    ],

    'payments' => [
        // Legacy flag — production live charges remain false (PO-P3-PAY-PROD Pending).
        'live_enabled' => false,
        // Explicitly opt in during local development ONLY when testing without Razorpay Test Mode keys.
        'allow_fake_gateway' => (bool) env('SUBSCRIPTION_ALLOW_FAKE_GATEWAY', false),
        'razorpay' => [
            'key_id' => env('RAZORPAY_KEY_ID', ''),
            'key_secret' => env('RAZORPAY_KEY_SECRET', ''),
            'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET', ''),
        ],
        // Offline bank-transfer modes for Internal CRM direct payment recording.
        'direct_payment' => [
            'modes' => [
                'neft' => ['label' => 'NEFT', 'requires_reference' => true, 'requires_cheque' => false, 'enabled' => true],
                'rtgs' => ['label' => 'RTGS', 'requires_reference' => true, 'requires_cheque' => false, 'enabled' => true],
                'imps' => ['label' => 'IMPS', 'requires_reference' => true, 'requires_cheque' => false, 'enabled' => true],
                'upi' => ['label' => 'UPI', 'requires_reference' => true, 'requires_cheque' => false, 'enabled' => true],
                'cheque' => ['label' => 'Cheque', 'requires_reference' => false, 'requires_cheque' => true, 'enabled' => true],
                'bank_deposit' => ['label' => 'Direct Bank Deposit', 'requires_reference' => true, 'requires_cheque' => false, 'enabled' => true],
                'cash' => ['label' => 'Cash', 'requires_reference' => false, 'requires_cheque' => false, 'enabled' => (bool) env('SUBSCRIPTION_DIRECT_CASH_ENABLED', false)],
                'other' => ['label' => 'Other Approved Mode', 'requires_reference' => true, 'requires_cheque' => false, 'enabled' => true],
            ],
        ],
    ],
];
