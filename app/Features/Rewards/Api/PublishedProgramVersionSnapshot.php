<?php

declare(strict_types=1);

namespace App\Features\Rewards\Api;

final readonly class PublishedProgramVersionSnapshot
{
    /** @param array<string, mixed>|null $eligibility */
    public function __construct(
        public string $versionId,
        public ?array $eligibility,
    ) {}
}
