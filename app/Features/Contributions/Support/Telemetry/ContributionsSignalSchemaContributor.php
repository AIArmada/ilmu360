<?php

declare(strict_types=1);

namespace App\Features\Contributions\Support\Telemetry;

final class ContributionsSignalSchemaContributor
{
    /** @return array<string, array<string, array{type: string, sensitivity: string}>> */
    public function schemas(): array
    {
        return [
            'contribution.institution_maps_place_selected' => ['has_website' => ['type' => 'boolean', 'sensitivity' => 'analytics'], 'social_profile_count' => ['type' => 'integer', 'sensitivity' => 'analytics']],
            'contribution.hub_tab_changed' => ['tab' => ['type' => 'string', 'sensitivity' => 'analytics']],
            'contribution.hub_launcher_clicked' => ['action' => ['type' => 'string', 'sensitivity' => 'analytics'], 'subject_type' => ['type' => 'string', 'sensitivity' => 'analytics']],
            'contribution.hub_record_finder_opened' => ['mode' => ['type' => 'string', 'sensitivity' => 'analytics'], 'subject_type' => ['type' => 'string', 'sensitivity' => 'analytics']],
            'contribution.hub_record_selected' => ['mode' => ['type' => 'string', 'sensitivity' => 'analytics'], 'subject_type' => ['type' => 'string', 'sensitivity' => 'analytics']],
            'contribution.hub_detail_opened' => ['kind' => ['type' => 'string', 'sensitivity' => 'analytics']],
            'contribution.request_cancelled' => ['request_type' => ['type' => 'string', 'sensitivity' => 'analytics'], 'subject_type' => ['type' => 'string', 'sensitivity' => 'analytics']],
            'contribution.membership_claim_cancelled' => ['subject_type' => ['type' => 'string', 'sensitivity' => 'analytics']],
        ];
    }
}
