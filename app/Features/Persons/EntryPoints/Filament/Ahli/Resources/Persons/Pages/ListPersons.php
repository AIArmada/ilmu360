<?php

declare(strict_types=1);

namespace App\Features\Persons\EntryPoints\Filament\Ahli\Resources\Persons\Pages;

use App\Features\Persons\EntryPoints\Filament\Ahli\Resources\Persons\PersonResource;
use App\Features\Persons\EntryPoints\Filament\Resources\Persons\Pages\ListPersons as AdminListPersons;

class ListPersons extends AdminListPersons
{
    #[\Override]
    protected static string $resource = PersonResource::class;
}
