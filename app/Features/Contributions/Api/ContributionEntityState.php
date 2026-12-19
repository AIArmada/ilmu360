<?php

declare(strict_types=1);

namespace App\Features\Contributions\Api;

interface ContributionEntityState
{
    /**
     * @return array<string, mixed>
     */
    public function stateFor(string $entityType, string $entityId): array;

    /**
     * @return array{accepts_partial_updates: bool, fields: list<array<string, mixed>>, conditional_rules: list<array<string, mixed>>, direct_edit_media_fields: list<string>}
     */
    public function contractForId(string $entityType, string $entityId): array;
}
