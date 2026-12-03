<?php

declare(strict_types=1);

$parseList = static function (mixed $value, bool $trimTrailingSlash = false): array {
    if (! is_string($value) || trim($value) === '') {
        return [];
    }

    return array_values(array_filter(array_map(
        static function (string $item) use ($trimTrailingSlash): ?string {
            $normalized = trim($item);

            if ($normalized === '') {
                return null;
            }

            return $trimTrailingSlash ? rtrim($normalized, '/') : $normalized;
        },
        explode(',', $value),
    )));
};

$appUrl = rtrim((string) env('APP_URL', 'http://localhost'), '/');

$redirectDomains = array_values(array_unique(array_filter([
    $appUrl,
    'http://localhost',
    'http://127.0.0.1',
    'http://[::1]',
    'https://chatgpt.com',
    ...$parseList(env('MCP_REDIRECT_DOMAINS'), true),
])));

$customSchemes = array_values(array_unique($parseList(env('MCP_CUSTOM_SCHEMES'))));

return [

    'rate_limits' => [
        'oauth_registration' => 10,
        'admin' => ['requests' => 120, 'write' => 30, 'expensive' => 10],
        'member' => ['requests' => 90, 'write' => 20, 'expensive' => 5],
    ],

    'image_prompts' => [
        'max_embedded_bytes' => 6 * 1024 * 1024,
        'max_image_bytes' => 2 * 1024 * 1024,
    ],

    'redirect_domains' => $redirectDomains,

    'custom_schemes' => $customSchemes,

    /*
    |--------------------------------------------------------------------------
    | Authorization Server
    |--------------------------------------------------------------------------
    |
    | Here you may configure the OAuth authorization server issuer identifier
    | per RFC 8414. This value appears in your protected resource and auth
    | server metadata endpoints. When null, this defaults to `url('/')`.
    |
    */

    'authorization_server' => env('MCP_AUTHORIZATION_SERVER', $appUrl),

];
