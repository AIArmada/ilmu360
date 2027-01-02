<?php

declare(strict_types=1);

namespace App\Features\Organizations\EntryPoints\Filament\Urus\Resources\Organizations\Pages;

use App\Features\Organizations\EntryPoints\Filament\Urus\Resources\Organizations\OrganizationResource;
use Filament\Resources\Pages\ListRecords;

final class ListOrganizations extends ListRecords
{
    #[\Override]
    protected static string $resource = OrganizationResource::class;

    /**
     * @return array<int, mixed>
     */
    #[\Override]
    protected function getHeaderActions(): array
    {
        return [];
    }
}
