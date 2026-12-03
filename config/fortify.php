<?php

declare(strict_types=1);

use Laravel\Fortify\Features;

return [

    'guard' => 'web',

    'passwords' => 'users',

    'username' => 'email',

    'email' => 'email',

    'lowercase_usernames' => true,

    'home' => '/dashboard',

    'prefix' => '',

    'domain' => null,

    'middleware' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Rate Limiting
    |--------------------------------------------------------------------------
    |
    | By default, Fortify will throttle logins to five requests per minute for
    | every email and IP address combination. However, if you would like to
    | specify a custom rate limiter to call then you may specify it here.
    |
    */

    'limiters' => [
        'login' => 'login',
        'two-factor' => 'two-factor',
        'verification' => 'account-verification',
    ],

    'views' => true,

    /*
    |--------------------------------------------------------------------------
    | Email Authentication
    |--------------------------------------------------------------------------
    |
    | Google is the only public authentication method for now. The email and
    | password forms stay in the application for the future email rollout;
    | enable this flag when those forms should be shown again.
    |
    */

    'email_authentication_enabled' => (bool) env('FORTIFY_EMAIL_AUTHENTICATION_ENABLED', false),

    'features' => [
        Features::registration(),
        Features::resetPasswords(),
        Features::emailVerification(),
        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
            // 'window' => 0,
        ]),
    ],

];
