<?php

declare(strict_types=1);

namespace App\Features\Contributions\Support\Telemetry;

use App\Platform\Telemetry\Contracts\SignalSchemaContributor;

final class ContributionsSignalSchemaContributor implements SignalSchemaContributor
{
    /** @return array<string, array<string, string>> */
    public function schemas(): array
    {
        return [
            'contribution.institution_maps_place_selected' => ['has_website' => 'boolean', 'social_profile_count' => 'integer'],
            'contribution.hub_tab_changed' => ['tab' => 'string'],
            'contribution.hub_launcher_clicked' => ['action' => 'string', 'subject_type' => 'string'],
            'contribution.hub_record_finder_opened' => ['mode' => 'string', 'subject_type' => 'string'],
            'contribution.hub_record_selected' => ['mode' => 'string', 'subject_type' => 'string'],
            'contribution.hub_detail_opened' => ['kind' => 'string'],
            'contribution.request_cancelled' => ['request_type' => 'string', 'subject_type' => 'string'],
            'contribution.membership_claim_cancelled' => ['subject_type' => 'string'],
        ];
    }
}
