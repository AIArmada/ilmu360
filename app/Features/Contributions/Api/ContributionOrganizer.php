<?php

declare(strict_types=1);

namespace App\Features\Contributions\Api;

final readonly class ContributionOrganizer
{
    public function __construct(
        public string $kind,
        public string $id,
    ) {}
}
