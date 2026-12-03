<?php

declare(strict_types=1);

namespace App\Platform\Mcp\EntryPoints\Http\Middleware;

use App\Models\PassportUser;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsurePassportMcpScope
{
    public function handle(Request $request, Closure $next): Response
    {
        $actor = $request->user();

        abort_if($actor instanceof PassportUser && ! $actor->tokenCan('mcp:use'), 403);

        return $next($request);
    }
}
