<?php

declare(strict_types=1);

namespace App\Features\Places\Api;

interface VenueWorkflow
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function createFromForm(array $payload): string;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function saveFromAdmin(array $payload, ?string $venueId = null): string;

    /**
     * @param  list<string>  $venueIds
     */
    public function delete(array $venueIds): int;

    public function changeStatus(string $venueId, string $status): void;

    /**
     * @param  list<string>  $venueIds
     */
    public function verifyPending(array $venueIds): void;

    public function syncSlug(string $venueId): bool;

    public function syncSlugsForName(string $name): bool;

    /** @return list<string> */
    public function verifiedIdsForAccount(string $accountId): array;

    public function detachVerifier(string $accountId): void;

    /** @param list<string> $venueIds */
    public function restoreVerifier(string $accountId, array $venueIds): void;
}
