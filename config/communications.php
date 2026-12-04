<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Sandbox Adapter Policy
    |--------------------------------------------------------------------------
    | Sandbox SMS & WhatsApp adapters are permitted strictly in testing or
    | explicitly authorized non-production local environments. Never production.
    */
    'allow_sandbox' => (bool) env('COMMUNICATIONS_ALLOW_SANDBOX', false),

    /*
    |--------------------------------------------------------------------------
    | Credit Low-Balance Threshold
    |--------------------------------------------------------------------------
    */
    'credit_low_threshold_micros' => (int) env('COMMUNICATIONS_CREDIT_LOW_THRESHOLD_MICROS', 5),

    /*
    |--------------------------------------------------------------------------
    | Delivery Job Retry & Stale Lock Policy
    |--------------------------------------------------------------------------
    */
    'delivery' => [
        'max_attempts' => (int) env('COMMUNICATIONS_MAX_ATTEMPTS', 3),
        'backoff_seconds' => [30, 120, 300],
        'stale_processing_seconds' => (int) env('COMMUNICATIONS_STALE_PROCESSING_SECONDS', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | Provider Callback Authentication
    |--------------------------------------------------------------------------
    */
    'callbacks' => [
        'max_skew_seconds' => (int) env('COMMUNICATIONS_CALLBACK_MAX_SKEW_SECONDS', 300),
        'sandbox_webhook_secret' => env('COMMUNICATIONS_SANDBOX_WEBHOOK_SECRET', ''),
    ],

    /*
    |--------------------------------------------------------------------------
    | Live Provider Adapter Settings
    |--------------------------------------------------------------------------
    */
    'providers' => [
        'laravel_mail' => [
            'enabled' => (bool) env('COMMUNICATIONS_EMAIL_ENABLED', true),
            'account_ref' => env('COMMUNICATIONS_EMAIL_ACCOUNT_REF', 'default_mailer'),
            'sender_identity' => env('MAIL_FROM_ADDRESS', ''),
            'webhook_secret' => env('COMMUNICATIONS_EMAIL_WEBHOOK_SECRET', ''),
        ],
        'http_sms' => [
            'enabled' => (bool) env('COMMUNICATIONS_SMS_ENABLED', false),
            'endpoint' => env('COMMUNICATIONS_SMS_ENDPOINT', ''),
            'api_key' => env('COMMUNICATIONS_SMS_API_KEY', ''),
            'account_ref' => env('COMMUNICATIONS_SMS_ACCOUNT_REF', ''),
            'sender_id' => env('COMMUNICATIONS_SMS_SENDER_ID', ''),
            'dlt_entity_id' => env('COMMUNICATIONS_SMS_DLT_ENTITY_ID', ''),
            'webhook_secret' => env('COMMUNICATIONS_SMS_WEBHOOK_SECRET', ''),
        ],
        'meta_whatsapp' => [
            'enabled' => (bool) env('META_WHATSAPP_ENABLED', false),
            'api_base' => env('META_WHATSAPP_API_BASE', 'https://graph.facebook.com/v21.0'),
            'phone_number_id' => env('META_WHATSAPP_PHONE_NUMBER_ID', ''),
            'business_account_id' => env('META_WHATSAPP_BUSINESS_ACCOUNT_ID', ''),
            'access_token' => env('META_WHATSAPP_ACCESS_TOKEN', ''),
            'app_secret' => env('META_WHATSAPP_APP_SECRET', ''),
            'sender_identity' => env('META_WHATSAPP_SENDER_PHONE', ''),
        ],
    ],
];
