<?php

declare(strict_types=1);

namespace App\Features\Organizations\EntryPoints\Filament\Urus\Resources\Organizations\Pages;

use App\Features\Organizations\EntryPoints\Filament\Urus\Resources\Organizations\OrganizationResource;
use Filament\Resources\Pages\ViewRecord;

final class ViewOrganization extends ViewRecord
{
    #[\Override]
    protected static string $resource = OrganizationResource::class;
}
