<?php

declare(strict_types=1);

namespace App\Features\Registration\Api\Data;

final readonly class CheckInSourceFacts
{
    public function __construct(
        public string $id,
        public ?string $eventRegistrationId,
        public ?string $checkInSource,
        public ?string $createdAt,
    ) {}
}
