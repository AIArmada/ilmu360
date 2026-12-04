<?php

declare(strict_types=1);

namespace App\Platform\Api\Http\Middleware;

use App\Models\User;
use App\Platform\Mcp\McpTokenManager;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

final readonly class RejectMcpApiToken
{
    public function __construct(private McpTokenManager $tokenManager) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->bearerToken() !== null) {
            $user = $request->user('sanctum');
            $token = $user instanceof User ? $user->currentAccessToken() : null;

            abort_if($token instanceof PersonalAccessToken && $this->tokenManager->isMcpToken($token), 403);
        }

        return $next($request);
    }
}
