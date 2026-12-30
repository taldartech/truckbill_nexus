<?php

/**
 * Opt-in local/testing demo workspace configuration.
 * Never used by DatabaseSeeder. Seeders refuse production.
 */
return [
    'password' => env('LOCAL_DEMO_PASSWORD'),
    'profile' => env('LOCAL_DEMO_PROFILE', 'standard'),
    'allow_workflow_seed' => filter_var(env('WORKFLOW_DEMO_SEED_ALLOWED', false), FILTER_VALIDATE_BOOL),
    'e2e' => [
        'force_test_database' => filter_var(env('E2E_FORCE_TEST_DATABASE', false), FILTER_VALIDATE_BOOL),
        'allow_demo_seed' => filter_var(env('E2E_ALLOW_DEMO_SEED', false), FILTER_VALIDATE_BOOL),
        'connection' => trim((string) env('E2E_CONNECTION', '')),
        'dev_database' => trim((string) env('E2E_DEV_DATABASE', '')),
    ],
];
