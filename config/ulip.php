<?php

declare(strict_types=1);

/**
 * ULIP integration configuration.
 *
 * Credentials must come from deployment secrets — never from the frontend.
 * Production dispatch requires ULIP_PRODUCTION_ENABLED in addition to credentials.
 */
return [
    'enabled' => (bool) env('ULIP_ENABLED', false),

    /**
     * Logical ULIP environment label recorded in audit/usage rows.
     * Values: mock | staging | production
     */
    'environment' => env('ULIP_ENVIRONMENT', 'mock'),

    /**
     * Explicit production gate. Having production credentials alone is insufficient.
     */
    'production_enabled' => (bool) env('ULIP_PRODUCTION_ENABLED', false),

    /**
     * When true (and environment=mock), gateway uses MockUlipTransport only.
     * Automated tests force mock transport regardless of credentials.
     */
    'force_mock' => (bool) env('ULIP_FORCE_MOCK', env('APP_ENV') === 'testing'),

    'base_url' => rtrim((string) env('ULIP_BASE_URL', 'https://www.ulipstaging.dpiit.gov.in'), '/'),

    /**
     * Optional override when login host differs from business API host (documented discrepancy).
     */
    'login_url' => env('ULIP_LOGIN_URL'),

    'username' => env('ULIP_USERNAME'),
    'password' => env('ULIP_PASSWORD'),

    'connect_timeout' => (float) env('ULIP_CONNECT_TIMEOUT', 5),
    'request_timeout' => (float) env('ULIP_REQUEST_TIMEOUT', 30),

    /**
     * Authentication lock lifetime (seconds). When unset, derived from
     * connect_timeout + request_timeout + buffer so the lock outlives login HTTP.
     */
    'auth_lock_seconds' => (int) env('ULIP_AUTH_LOCK_SECONDS', 0),

    /**
     * TLS certificate verification for live ULIP HTTPS calls.
     */
    'tls_verify' => (bool) env('ULIP_TLS_VERIFY', true),

    /**
     * Additional approved upstream hosts (beyond base_url / login_url hosts).
     *
     * @var list<string>
     */
    'allowed_hosts' => array_values(array_filter(array_map(
        static fn (string $host): string => strtolower(trim($host)),
        explode(',', (string) env('ULIP_ALLOWED_HOSTS', '')),
    ))),

    /**
     * Conservative token cache TTL (seconds). Doc: ~30 minutes inactivity.
     * Refresh sliding window on successful business calls when enabled.
     */
    'token_ttl_seconds' => (int) env('ULIP_TOKEN_TTL_SECONDS', 25 * 60),
    'token_sliding_refresh' => (bool) env('ULIP_TOKEN_SLIDING_REFRESH', true),

    'redis_prefix' => env('ULIP_REDIS_PREFIX', 'ulip'),

    'quota_timezone' => env('ULIP_QUOTA_TIMEZONE', 'Asia/Kolkata'),

    /**
     * Minimum transaction-log retention (days). SOP requires ≥ 1 year.
     * Values below 365 are clamped at runtime.
     */
    'audit_retention_days' => max(365, (int) env('ULIP_AUDIT_RETENTION_DAYS', 365)),

    /**
     * Soft-delete (archive) transaction rows older than retention.
     * Destructive hard-delete is never performed by the scheduler.
     */
    'audit_archive_enabled' => (bool) env('ULIP_AUDIT_ARCHIVE_ENABLED', true),

    /**
     * Production CRM “Add to Lead” / lead update from MCA requires explicit enablement
     * after approved use-case documentation.
     */
    'mca_crm_purpose_enabled' => (bool) env('ULIP_MCA_CRM_PURPOSE_ENABLED', false),

    'retry' => [
        'max_auth_retries' => 1,
        'max_transient_retries' => (int) env('ULIP_TRANSIENT_RETRIES', 0),
    ],

    'purposes' => [
        'internal_lead_identification' => 'Internal lead identification and verification',
        'internal_staging_test' => 'Authorized Internal Team staging test',
        'internal_admin_probe' => 'Authorized Internal Team API probe',
    ],

    'default_purpose' => 'internal_lead_identification',
];
