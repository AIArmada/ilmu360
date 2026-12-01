<?php

declare(strict_types=1);

return [
    'name' => env('APP_NAME', 'Laravel'),

    'version' => env('APP_VERSION'),

    'env' => env('APP_ENV', 'production'),

    'debug' => (bool) env('APP_DEBUG', false),

    'url' => env('APP_URL', 'http://localhost'),

    'timezone' => 'UTC',

    // Display fallback when viewer timezone is not provided by profile/header/cookie/session.
    'default_user_timezone' => env('APP_DEFAULT_USER_TIMEZONE', 'Asia/Kuala_Lumpur'),

    'locale' => env('APP_LOCALE', 'ms'),

    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'),

    'faker_locale' => env('APP_FAKER_LOCALE', 'ms_MY'),

    'supported_locales' => [
        'ms' => 'Melayu',
        'id' => 'Bahasa Indonesia',
        'en' => 'English',
        'ar' => 'العربية',
        'zh' => '中文',
        'ta' => 'தமிழ்',
        'jv' => 'Jawa',
    ],

    'public_menu_locales' => [
        'ms',
        'en',
        'jv',
    ],

    'rtl_locales' => [
        'ar',
    ],

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', (string) env('APP_PREVIOUS_KEYS', ''))
        ),
    ],

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

];
