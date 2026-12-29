<?php

declare(strict_types=1);

namespace App\Features\Places\EntryPoints\Filament\Resources\Spaces\Pages;

use AIArmada\FilamentEvents\Resources\VenueSpaceResource\Pages\ListVenueSpaces as PackageListVenueSpaces;
use App\Features\Places\EntryPoints\Filament\Resources\Spaces\SpaceResource;

class ListSpaces extends PackageListVenueSpaces
{
    #[\Override]
    protected static string $resource = SpaceResource::class;
}
