<?php

declare(strict_types=1);

namespace App\Platform\Api\Resources;

use Filament\Resources\Resource;

/**
 * @phpstan-import-type AdminResourceMeta from AdminResourceMetadataBuilder
 */
interface FilamentBackedResourceDefinition extends ResourceReader
{
    /** @return class-string<resource> */
    public function resourceClass(): string;

    /** @return AdminResourceMeta */
    public function metadata(ResourceActor $actor): array;

    /** @return list<array{key: string, label: string, type: string, options?: array<string, string>}> */
    public function filters(ResourceActor $actor): array;

    public function writer(): ?ResourceWriter;
}
