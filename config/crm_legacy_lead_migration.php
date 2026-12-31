<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Legacy CRM lead migration
    |--------------------------------------------------------------------------
    |
    | Read-only extract from truckbill_admin. Credentials belong in the
    | environment. Do not commit customer reports or populated secrets.
    |
    */

    'source_application' => 'truckbill_admin',

    'connection' => env('LEGACY_CRM_MIGRATION_CONNECTION', 'legacy'),

    'timestamp_timezone' => env('LEGACY_DB_TIMESTAMP_TIMEZONE', 'Asia/Kolkata'),

    'batch_size' => (int) env('LEGACY_CRM_MIGRATION_BATCH_SIZE', 100),

    'lock_seconds' => (int) env('LEGACY_CRM_MIGRATION_LOCK_SECONDS', 7200),

    'actor_email' => env('LEGACY_CRM_MIGRATION_ACTOR_EMAIL'),

    'fallback_assignee_email' => env('LEGACY_CRM_MIGRATION_FALLBACK_ASSIGNEE_EMAIL'),

    'report_directory' => 'crm-legacy-lead-migrations',

    /*
    | Optional explicit executive map. Keys are legacy user ids or emails.
    | Values are Nexus internal user emails. Unlisted users match by email.
    |
    | '12' => 'sales@example.com',
    | 'legacy.sales@example.com' => 'sales@example.com',
    */
    'executive_map' => [],

];
