<?php

declare(strict_types=1);

namespace App\Features\Institutions\Api;

use App\Features\Institutions\Api\Enums\InstitutionType;

/** Institution Google Maps selection for contribution and event forms. */
interface InstitutionMapsSelection
{
    /** @return array{place_id: string, address: array<string, mixed>, display_name: string|null, inferred_type: string|null, website_url: string|null, autofilled_contacts: list<array<string, mixed>>, autofilled_social_profiles: list<array<string, mixed>>} */
    public function resolve(string $placeId, string $validationKey): array;

    /**
     * @param  array<string, mixed>  $formState
     * @param  array<string, mixed>  $selection
     * @param  array<string, mixed>|null  $previousSelection
     * @return array{state: array<string, mixed>, autofilled_contacts: list<array<string, mixed>>, autofilled_social_profiles: list<array<string, mixed>>, autofilled_name: string|null, autofilled_type: string|null}
     */
    public function merge(array $formState, array $selection, ?array $previousSelection = null): array;

    /** @param array<string, mixed> $place */
    public function inferType(array $place): ?InstitutionType;
}
