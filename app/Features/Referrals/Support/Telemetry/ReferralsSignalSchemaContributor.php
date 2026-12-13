<?php

declare(strict_types=1);

namespace App\Features\Referrals\Support\Telemetry;

use App\Platform\Telemetry\Contracts\SignalSchemaContributor;

final class ReferralsSignalSchemaContributor implements SignalSchemaContributor
{
    /** @return array<string, array<string, string>> */
    public function schemas(): array
    {
        return [
            'referrals.invite_created' => ['program_id' => 'string', 'invite_id' => 'string', 'surface' => 'string'],
            'referrals.invite_accepted' => ['program_id' => 'string', 'invite_id' => 'string', 'surface' => 'string'],
        ];
    }
}
