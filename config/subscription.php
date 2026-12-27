<?php

/**
 * Confirmed subscription commercial defaults (Rules §15).
 * Entitlement action matrices remain Pending (AUD-CON-006).
 *
 * Razorpay is a single credential-driven integration:
 * - Administration may enable/disable Razorpay and store encrypted credentials.
 * - Environment variables provide deployment-isolated fallback credentials.
 * - Razorpay itself determines transaction environment from the supplied API keys.
 * - Application code does not classify or reject rzp_test_/rzp_live_ prefixes.
 *
 * Env fallback (when no Administration row exists):
 * - RAZORPAY_ENABLED
 * - RAZORPAY_KEY_ID
 * - RAZORPAY_KEY_SECRET
 * - RAZORPAY_WEBHOOK_SECRET
 *
 * When disabled or credentials are incomplete, DisabledPaymentGateway is bound (fail-closed).
 * Verified Direct Payment remains independent. Automated tests rebind PaymentGateway to
 * Tests\Support\Payments\HarnessPaymentGateway.
 */
return [
    'timezone' => env('SUBSCRIPTION_TIMEZONE', 'Asia/Kolkata'),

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
        'default_sac_code' => env('SUBSCRIPTION_SAC_CODE', '998315'),
        'invoice_number_prefix' => env('SUBSCRIPTION_INVOICE_PREFIX', 'TB'),
        // Financial year starts April (India) — configurable.
        'financial_year_start_month' => (int) env('SUBSCRIPTION_FY_START_MONTH', 4),
        // Statutory service-invoice issuance window (GST Section 31(2) / Rule 47: 30 days from supply/payment).
        'statutory_issuance_window_days' => (int) env('SUBSCRIPTION_INVOICE_STATUTORY_DAYS', 30),
    ],

    'payments' => [
        'razorpay' => [
            // Deployment fallback only; Administration DB config takes precedence when present.
            'enabled' => (bool) env('RAZORPAY_ENABLED', false),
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
