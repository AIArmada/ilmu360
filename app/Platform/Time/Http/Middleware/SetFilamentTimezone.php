<?php

namespace App\Platform\Time\Http\Middleware;

use AIArmada\CommerceSupport\Support\UserTimezoneResolver;
use Closure;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SetFilamentTimezone
{
    public const string RESOLUTION_ATTRIBUTE = 'app.presentation_timezone';

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $resolution = UserTimezoneResolver::resolveWithSource($request);
        $timezone = $resolution['timezone'];

        FilamentTimezone::set($timezone);

        $request->attributes->set(self::RESOLUTION_ATTRIBUTE, $resolution);

        if ($request->hasSession()) {
            $request->session()->put('user_timezone', $timezone);
        }

        return $next($request);
    }
}
