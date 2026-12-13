<?php

declare(strict_types=1);

namespace App\Features\Feedback\Support\Telemetry;

use App\Platform\Telemetry\Contracts\SignalSchemaContributor;

final class FeedbackSignalSchemaContributor implements SignalSchemaContributor
{
    /** @return array<string, array<string, string>> */
    public function schemas(): array
    {
        return [
            'app_feedback.submitted' => ['category' => 'string', 'status' => 'string'],
        ];
    }
}
