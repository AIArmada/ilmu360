<?php

declare(strict_types=1);

namespace App\Features\Identity\Support\Telemetry;

use App\Platform\Telemetry\Contracts\SignalSchemaContributor;

final class IdentitySignalSchemaContributor implements SignalSchemaContributor
{
    /** @return array<string, array<string, string>> */
    public function schemas(): array
    {
        return [
            'auth.login' => ['method' => 'string', 'created_account' => 'boolean'],
            'auth.signup.completed' => ['has_email' => 'boolean', 'has_phone' => 'boolean'],
            'auth.password_reset.completed' => [],
            'auth.email_verified' => [],
        ];
    }
}
