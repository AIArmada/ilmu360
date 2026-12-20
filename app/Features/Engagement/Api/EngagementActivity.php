<?php

declare(strict_types=1);

namespace App\Features\Engagement\Api;

use Carbon\CarbonImmutable;

final readonly class EngagementActivity
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $id,
        public string $actorType,
        public string $actorId,
        public ?string $status,
        public ?CarbonImmutable $occurredAt,
        public array $metadata = [],
    ) {}
}
