<?php

declare(strict_types=1);

namespace App\Platform\Time\Http\Middleware;

use App\Shared\Contracts\AccountTimezoneUpdater;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final readonly class PersistAccountTimezone
{
    public function __construct(private AccountTimezoneUpdater $accountSettings) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $resolution = $request->attributes->get(SetFilamentTimezone::RESOLUTION_ATTRIBUTE);
        $user = Auth::user();

        if ($user !== null && is_array($resolution)
            && is_string($resolution['timezone'] ?? null)
            && in_array($resolution['source'] ?? null, ['preferred', 'header', 'request_input', 'cookie'], true)
            && data_get($user, 'timezone') !== $resolution['timezone']) {
            $this->accountSettings->updateTimezone((string) $user->getAuthIdentifier(), $resolution['timezone']);
        }

        return $next($request);
    }
}
