<?php

declare(strict_types=1);

namespace App\Shared\Auth;

use Illuminate\Http\Request;

class IntendedRedirect
{
    public static function captureFromRequest(Request $request): ?string
    {
        $redirect = self::sanitize($request->query('redirect'), $request);

        if ($redirect !== null) {
            $request->session()->put('url.intended', $redirect);
        }

        return $redirect;
    }

    public static function loginUrl(?string $redirect = null): string
    {
        return route('login', self::queryParameters($redirect));
    }

    public static function registerUrl(?string $redirect = null): string
    {
        return route('register', self::queryParameters($redirect));
    }

    public static function socialiteUrl(string $provider, ?string $redirect = null): string
    {
        return route('socialite.redirect', ['provider' => $provider, ...self::queryParameters($redirect)]);
    }

    /**
     * @return array{redirect?: string}
     */
    public static function queryParameters(?string $redirect = null): array
    {
        $redirect = self::sanitize($redirect);

        if ($redirect === null) {
            return [];
        }

        return ['redirect' => $redirect];
    }

    public static function logoutTarget(Request $request): string
    {
        $redirect = self::sanitize($request->input('redirect'), $request)
            ?? self::sanitize($request->headers->get('referer'), $request);

        return $redirect ?? route('home');
    }

    public static function sanitize(mixed $redirect, ?Request $request = null): ?string
    {
        if (! is_string($redirect) || preg_match('/[\x00-\x1F\x7F]/', $redirect) === 1) {
            return null;
        }

        $redirect = trim($redirect);

        if ($redirect === '') {
            return null;
        }

        if (str_starts_with($redirect, '/')) {
            $path = parse_url($redirect, PHP_URL_PATH);

            return ! str_starts_with($redirect, '//') && is_string($path) && self::isLocalPath($path)
                ? $redirect
                : null;
        }

        if (! filter_var($redirect, FILTER_VALIDATE_URL)) {
            return null;
        }

        $request ??= request();

        $parts = parse_url($redirect);

        if (! is_array($parts)) {
            return null;
        }

        if (! in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            || ($parts['host'] ?? null) !== $request->getHost()) {
            return null;
        }

        $path = $parts['path'] ?? '/';
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';

        return self::isLocalPath($path) ? $path.$query : null;
    }

    private static function isLocalPath(string $path): bool
    {
        $decoded = rawurldecode($path);

        return str_starts_with($decoded, '/')
            && ! str_starts_with($decoded, '//')
            && ! str_contains($decoded, '\\')
            && preg_match('/[\x00-\x1F\x7F]/', $decoded) !== 1;
    }
}
