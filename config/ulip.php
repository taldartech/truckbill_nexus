<?php

declare(strict_types=1);

/**
 * ULIP integration configuration.
 *
 * Preferred deployment secrets: ULIP_BASE_URL, ULIP_USERNAME, ULIP_PASSWORD.
 * Staging vs production is derived from APP_ENV (no runtime environment switch).
 * Production dispatch still requires ULIP_PRODUCTION_ENABLED.
 */
return [
    /**
     * Master module switch. When false, UlipService rejects all executions.
     */
    'enabled' => (bool) env('ULIP_ENABLED', false),

    'base_url' => rtrim((string) env('ULIP_BASE_URL', 'https://www.ulipstaging.dpiit.gov.in'), '/'),

    /**
     * Optional login path/URL when auth host differs from business API host
     * (documented ULIP discrepancy — do not invent a resolution).
     */
    'login_url' => env('ULIP_LOGIN_URL'),

    'username' => env('ULIP_USERNAME'),
    'password' => env('ULIP_PASSWORD'),

    /**
     * Optional local SOCKS5 proxy for sandbox access via an SSH tunnel
     * (example: socks5h://127.0.0.1:1080). Empty = direct connection.
     */
    'proxy_url' => env('ULIP_PROXY_URL'),

    /**
     * Explicit production authorization gate (SOP). Credentials alone are insufficient.
     */
    'production_enabled' => (bool) env('ULIP_PRODUCTION_ENABLED', false),

    /**
     * Production CRM “Add to Lead” / lead update from MCA requires explicit enablement.
     */
    'mca_crm_purpose_enabled' => (bool) env('ULIP_MCA_CRM_PURPOSE_ENABLED', false),

    /*
    | Fixed technical defaults — not operator-configurable.
    */
    'connect_timeout' => 5.0,
    'request_timeout' => 30.0,
    'token_ttl_seconds' => 30 * 60,
    'tls_verify' => true,
    'audit_retention_days' => 365,

    /**
     * Customer GSTIN verification in production stays off until the ULIP use case is authorized.
     * This is not an environment variable.
     */
    'gst_verification_purpose_enabled' => false,

    /**
     * Customer E-Way Bill lookup in production stays off until the ULIP use case is authorized.
     * This is not an environment variable.
     */
    'ewaybill_lookup_purpose_enabled' => false,

    /**
     * Customer driving-licence verification in production stays off until the ULIP use case is authorized.
     * This is not an environment variable.
     */
    'sarathi_verification_purpose_enabled' => false,

    /**
     * Customer Udyam lookup in production stays off until the ULIP use case is authorized.
     * This is not an environment variable.
     */
    'udyam_verification_purpose_enabled' => false,

    /**
     * Customer E-Challan lookup in production stays off until the ULIP use case is authorized.
     * This is not an environment variable.
     */
    'echallan_lookup_purpose_enabled' => false,

    /**
     * Customer VAHAN lookup in production stays off until the ULIP use case is authorized.
     * This is not an environment variable.
     */
    'vahan_lookup_purpose_enabled' => false,

    /**
     * Customer Telangana VAHAN lookup in production stays off until the ULIP use case is authorized.
     * This is not an environment variable.
     */
    'tgvahan_lookup_purpose_enabled' => false,

    /**
     * Customer FASTag lookups in production stay off until the ULIP use case is authorized.
     * This is not an environment variable.
     */
    'fastag_lookup_purpose_enabled' => false,

    /**
     * Customer toll tariff lookup in production stays off until the ULIP use case is authorized.
     * This is not an environment variable.
     */
    'toll_lookup_purpose_enabled' => false,

    /**
     * Automatic FASTAG_01 synchronization for active OwnFleet trips.
     * Disabled until ULIP approves scheduled usage. This is not an environment variable.
     */
    'fastag_auto_sync_enabled' => false,
    'fastag_auto_sync_interval_hours' => 12,

    'purposes' => [
        'internal_lead_identification' => 'Internal lead identification and verification',
        'internal_staging_test' => 'Authorized Internal Team staging test',
        'internal_admin_probe' => 'Authorized Internal Team API probe',
        'business_gstin_verification' => 'Verify a GSTIN while maintaining a company, branch, or party',
        'business_ewaybill_lookup' => 'Look up an E-Way Bill while creating or editing a bilty',
        'business_sarathi_verification' => 'Verify a driving licence while creating or editing a driver',
        'business_udyam_verification' => 'Look up a Udyam registration while creating or editing a company or party',
        'business_echallan_lookup' => 'Look up e-Challan records for a vehicle',
        'business_vahan_lookup' => 'Look up VAHAN vehicle details while maintaining a truck or vehicle document',
        'business_tgvahan_lookup' => 'Look up Telangana VAHAN vehicle details while creating a truck',
        'business_fastag_crossings' => 'Fetch FASTag toll crossings for an OwnFleet trip',
        'business_fastag_details' => 'Fetch FASTag details for a truck',
        'business_toll_rates' => 'Look up published toll plaza tariffs for an OwnFleet trip',
    ],

    'default_purpose' => 'internal_lead_identification',
];
