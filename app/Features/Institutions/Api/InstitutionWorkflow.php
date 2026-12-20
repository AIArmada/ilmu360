<?php

declare(strict_types=1);

namespace App\Features\Institutions\Api;

interface InstitutionWorkflow
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function createFromContribution(array $payload, string $proposerId): string;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function createFromForm(array $payload, ?string $actorId = null): string;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function saveFromAdmin(array $payload, string $actorId, ?string $institutionId = null): string;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function createVerifiedFromContribution(array $payload): string;

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed> Changed attributes.
     */
    public function applyContribution(string $institutionId, array $payload): array;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function syncRelations(string $institutionId, array $payload): void;

    /**
     * @param  list<string>  $institutionIds
     */
    public function verifyPending(array $institutionIds): void;

    public function changeStatus(string $institutionId, string $status): void;

    /** @return list<string> */
    public function verifiedIdsForAccount(string $accountId): array;

    public function detachVerifier(string $accountId): void;

    /**
     * @param  list<string>  $institutionIds
     */
    public function restoreVerifier(string $accountId, array $institutionIds): void;

    public function syncSlugsForName(string $name, ?string $exceptInstitutionId = null): bool;

    public function syncSlug(string $institutionId): bool;

    public function syncSearchProjection(string $institutionId): void;

    public function recordImportExclusion(string $source, string $externalRef, string $institutionId): void;

    public function enforceSinglePrimaryName(string $nameId, string $institutionId, bool $isPrimary): void;

    /**
     * @param  list<string>  $institutionIds
     */
    public function delete(array $institutionIds): int;

    public function withContributionModel(string $institutionId, callable $callback): void;

    /** @param array<int|string, mixed> $gallery */
    public function syncContributionMedia(string $institutionId, mixed $logo, mixed $cover, ?array $gallery): void;
}
