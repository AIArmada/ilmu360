<?php

declare(strict_types=1);

namespace App\Features\Mcp\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;

final class McpDocumentationContext
{
    /** @return list<string> */
    public static function keys(Request $request): array
    {
        $user = $request->user();

        if (! $user instanceof Authenticatable || trim((string) $user->getAuthIdentifier()) === '') {
            return [];
        }

        $actor = hash('sha256', strtolower($user::class)."\0".$user->getAuthIdentifier());
        $remaining = 256;
        $sessionIds = array_values(array_unique(self::sessionIds($request->meta() ?? [], '', $remaining)));

        if (count($sessionIds) > 1) {
            throw ValidationException::withMessages(['_meta' => 'Conflicting MCP session identifiers.']);
        }

        if ($sessionIds === []) {
            return ['actor:'.$actor];
        }

        return ['session:'.$actor.':'.hash('sha256', $sessionIds[0])];
    }

    /**
     * @param  array<array-key, mixed>  $meta
     * @return list<string>
     */
    private static function sessionIds(array $meta, string $parent, int &$remaining, int $depth = 0): array
    {
        if ($depth >= 8 && $meta !== []) {
            throw ValidationException::withMessages(['_meta' => 'MCP metadata nesting exceeds the limit.']);
        }

        $ids = [];

        foreach ($meta as $key => $value) {
            if ($remaining-- <= 0) {
                throw ValidationException::withMessages(['_meta' => 'MCP metadata exceeds the limit.']);
            }

            $segment = preg_replace('/[^a-z0-9]+/', '', strtolower((string) $key)) ?? '';

            $isSessionId = in_array($segment, ['sessionid', 'mcpsessionid'], true)
                || ($segment === 'id' && in_array($parent, ['session', 'mcpsession'], true));

            if (! $isSessionId) {
                if (is_array($value)) {
                    $ids = [...$ids, ...self::sessionIds($value, $segment, $remaining, $depth + 1)];
                }

                continue;
            }

            if (! is_string($value) || strlen($value) > 256 || trim($value) === '') {
                throw ValidationException::withMessages(['_meta' => 'Invalid MCP session identifier.']);
            }

            $ids[] = trim($value);
        }

        return $ids;
    }
}
