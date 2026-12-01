<?php

declare(strict_types=1);

namespace App\Features\Institutions\Api;

/**
 * Institutions publishes the contribution projection for institution subjects.
 *
 * Contributions resolves this contract by the persisted morph alias and
 * composes form contracts, current state and update validation without
 * importing the Institution model or private Institutions schema.
 */
interface ContributionProjection
{
    /** @return array{accepts_partial_updates: bool, fields: list<array<string, mixed>>, conditional_rules: list<array<string, mixed>>, direct_edit_media_fields: list<string>} */
    public function contractFor(string $subjectId): array;

    /**
     * Exact existing state wire fields.
     *
     * @return array<string, mixed>
     */
    public function stateFor(string $subjectId): array;

    /**
     * @return array<string, mixed>
     */
    public function updateRulesFor(string $subjectId): array;
}
