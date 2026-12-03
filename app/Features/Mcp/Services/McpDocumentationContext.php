<?php

declare(strict_types=1);

namespace App\Features\Mcp\Services;

use Illuminate\Contracts\Auth\Authenticatable;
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

        $actor = hash('sha256', strtolower($user::class)."\0".(string) $user->getAuthIdentifier());
        $remaining = 256;
        $sessionIds = self::sessionIds($request->meta() ?? [], '', $remaining);

        if ($sessionIds === []) {
            return ['actor:'.$actor];
        }

        return array_values(array_unique(array_map(
            static fn (string $sessionId): string => 'session:'.$actor.':'.hash('sha256', $sessionId),
            $sessionIds,
        )));
    }

    /**
     * @param array<array-key, mixed> $meta
     * @return list<string>
     */
    private static function sessionIds(array $meta, string $parent, int &$remaining, int $depth = 0): array
    {
        if ($depth >= 8) {
            return [];
        }

        $ids = [];

        foreach ($meta as $key => $value) {
            if ($remaining-- <= 0 || count($ids) >= 8) {
                break;
            }

            $segment = preg_replace('/[^a-z0-9]+/', '', strtolower((string) $key)) ?? '';

            if (is_array($value)) {
                $ids = [...$ids, ...self::sessionIds($value, $segment, $remaining, $depth + 1)];

                continue;
            }

            if (! is_string($value) || strlen($value) > 256) {
                continue;
            }

            $sessionId = trim($value);

            if ($sessionId !== '' && (in_array($segment, ['sessionid', 'mcpsessionid'], true)
                || ($segment === 'id' && in_array($parent, ['session', 'mcpsession'], true)))) {
                $ids[] = $sessionId;
            }
        }

        return array_slice($ids, 0, 8);
    }
}
