<?php

declare(strict_types=1);

namespace App\Platform\Mcp;

use App\Models\PassportUser;
use App\Models\User;
use Illuminate\Support\Str;

final class McpAuthenticatedUserResolver
{
    /** @var array<string, User> */
    private array $resolved = [];

    public function resolve(mixed $actor): ?User
    {
        if ($actor instanceof User) {
            return $actor;
        }

        if (! $actor instanceof PassportUser) {
            return null;
        }

        $identifier = (string) $actor->getAuthIdentifier();

        if (! Str::isUuid($identifier)) {
            return null;
        }

        if (isset($this->resolved[$identifier])) {
            return $this->resolved[$identifier];
        }

        $user = User::query()->find($identifier);

        if (! $user instanceof User) {
            return null;
        }

        return $this->resolved[$identifier] = $user;
    }
}
