<?php

declare(strict_types=1);

namespace App\Features\Identity\Support\Telemetry;

final class IdentitySignalSchemaContributor
{
    /** @return array<string, array<string, array{type: string, sensitivity: string}>> */
    public function schemas(): array
    {
        return [
            'auth.login' => ['method' => ['type' => 'string', 'sensitivity' => 'analytics'], 'created_account' => ['type' => 'boolean', 'sensitivity' => 'analytics']],
            'auth.signup.completed' => ['has_email' => ['type' => 'boolean', 'sensitivity' => 'analytics'], 'has_phone' => ['type' => 'boolean', 'sensitivity' => 'analytics']],
            'auth.password_reset.completed' => [],
            'auth.email_verified' => [],
        ];
    }
}
