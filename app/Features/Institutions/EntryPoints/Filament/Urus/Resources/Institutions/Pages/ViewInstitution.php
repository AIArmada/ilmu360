<?php

declare(strict_types=1);

namespace App\Features\Institutions\EntryPoints\Filament\Urus\Resources\Institutions\Pages;

use App\Features\Institutions\EntryPoints\Filament\Urus\Resources\Institutions\InstitutionResource;

class ViewInstitution extends \App\Features\Institutions\EntryPoints\Filament\Resources\Institutions\Pages\ViewInstitution
{
    #[\Override]
    protected static string $resource = InstitutionResource::class;
}
