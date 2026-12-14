<?php

declare(strict_types=1);

namespace App\Platform\Telemetry\EntryPoints\ApiDocumentation;

use App\Platform\ApiDocumentation\Contracts\RequestExampleContributor;

final class MobileTelemetryRequestExampleContributor implements RequestExampleContributor
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public function examples(): array
    {
        return [
            'post mobile/telemetry/consent' => ['decision' => 'allow'],
        ];
    }
}
