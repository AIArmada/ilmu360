<?php

declare(strict_types=1);

namespace App\Features\Feedback\Support\Telemetry;

final class FeedbackSignalSchemaContributor
{
    /** @return array<string, array<string, array{type: string, sensitivity: string}>> */
    public function schemas(): array
    {
        return [
            'app_feedback.submitted' => ['category' => ['type' => 'string', 'sensitivity' => 'analytics'], 'status' => ['type' => 'string', 'sensitivity' => 'analytics']],
        ];
    }
}
