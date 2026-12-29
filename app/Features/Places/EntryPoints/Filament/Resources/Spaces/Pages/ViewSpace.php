<?php

declare(strict_types=1);

namespace App\Features\Places\EntryPoints\Filament\Resources\Spaces\Pages;

use AIArmada\FilamentEvents\Resources\VenueSpaceResource\Pages\ViewVenueSpace as PackageViewVenueSpace;
use App\Features\Places\EntryPoints\Filament\Resources\Spaces\SpaceResource;

class ViewSpace extends PackageViewVenueSpace
{
    #[\Override]
    protected static string $resource = SpaceResource::class;
}
