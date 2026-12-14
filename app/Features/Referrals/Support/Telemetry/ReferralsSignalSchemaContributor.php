<?php

declare(strict_types=1);

namespace App\Features\Referrals\Support\Telemetry;

final class ReferralsSignalSchemaContributor
{
    /** @return array<string, array<string, array{type: string, sensitivity: string}>> */
    public function schemas(): array
    {
        return [
            'referrals.invite_created' => ['program_id' => ['type' => 'string', 'sensitivity' => 'analytics'], 'invite_id' => ['type' => 'string', 'sensitivity' => 'analytics'], 'surface' => ['type' => 'string', 'sensitivity' => 'analytics']],
            'referrals.invite_accepted' => ['program_id' => ['type' => 'string', 'sensitivity' => 'analytics'], 'invite_id' => ['type' => 'string', 'sensitivity' => 'analytics'], 'surface' => ['type' => 'string', 'sensitivity' => 'analytics']],
        ];
    }
}
