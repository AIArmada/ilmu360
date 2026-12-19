<?php

declare(strict_types=1);

return [

    'enabled' => env('BLAZE_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Debug Mode
    |--------------------------------------------------------------------------
    |
    | Enables Blaze debug tooling (overlay + profiler routes).
    | Keep disabled in production environments.
    |
    */

    'debug' => env('BLAZE_DEBUG', false),
];
