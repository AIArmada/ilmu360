<?php

declare(strict_types=1);

namespace App\Platform\Api\Resources;

interface ResourceReader extends ResourceDefinition
{
    /**
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function list(ResourceActor $actor, ResourceQuery $query): array;

    /**
     * @return array{data: array{resource?: array<string, mixed>, record: array<string, mixed>}}
     */
    public function show(ResourceActor $actor, string $recordId): array;

    /**
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function related(ResourceActor $actor, string $recordId, string $relation, ResourceQuery $query): array;

    /**
     * @return array{data: array{resource_key: string, record_key: string, media: list<array<string, mixed>>, media_count: int, card_image_url?: string|null, poster_url?: string|null, cover_url?: string|null}}
     */
    public function media(ResourceActor $actor, string $recordId): array;
}
