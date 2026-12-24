<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Headless Chrome PDF renderer
    |--------------------------------------------------------------------------
    |
    | Read these values through config() so php-fpm and config:cache keep working.
    | Production debug must remain off: APP_ENV=production and APP_DEBUG=false.
    |
    */

    'chrome_binary' => env('PRINT_CHROME_BINARY'),

    'chrome_timeout_seconds' => (int) env('PRINT_CHROME_TIMEOUT', 45),

    'chrome_no_sandbox' => filter_var(
        env('PRINT_CHROME_NO_SANDBOX', PHP_OS_FAMILY !== 'Darwin'),
        FILTER_VALIDATE_BOOLEAN,
    ),

    'chrome_in_tests' => filter_var(env('PRINT_CHROME_IN_TESTS', false), FILTER_VALIDATE_BOOLEAN),

];
