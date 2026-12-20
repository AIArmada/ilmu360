<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Api;

final readonly class OutcomeCorrectionSnapshot
{
    public function __construct(
        public string $id,
        public string $conversionId,
        public string $businessKey,
        public string $reason,
        public ?string $actorType,
        public ?string $actorId,
        public string $occurredAt,
        public string $createdAt,
        public string $updatedAt,
    ) {}
}
