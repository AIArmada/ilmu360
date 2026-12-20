<?php

declare(strict_types=1);

namespace App\Features\Institutions\Api;

final readonly class InstitutionSummary
{
    public function __construct(
        public string $id,
        public string $title,
        public ?string $slug,
        public ?string $status,
        public ?string $publicUrl,
        public ?string $adminUrl,
        public ?string $imageUrl,
        public ?string $institutionType = null,
    ) {}
}
