<?php

declare(strict_types=1);

namespace App\Features\Persons\EntryPoints\Filament\Resources\Persons\Pages;

use AIArmada\FilamentPersons\Resources\PersonResource\Pages\ListPersons as PackageListPersons;
use App\Features\Persons\EntryPoints\Filament\Concerns\ReordersFeaturedPersons;
use App\Features\Persons\EntryPoints\Filament\Resources\Persons\PersonResource;

class ListPersons extends PackageListPersons
{
    use ReordersFeaturedPersons;

    #[\Override]
    protected static string $resource = PersonResource::class;
}
