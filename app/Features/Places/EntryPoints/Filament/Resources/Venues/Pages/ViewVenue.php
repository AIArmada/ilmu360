<?php

declare(strict_types=1);

namespace App\Features\Places\EntryPoints\Filament\Resources\Venues\Pages;

use AIArmada\FilamentEvents\Resources\VenueResource\Pages\ViewVenue as PackageViewVenue;
use App\Features\Places\EntryPoints\Filament\Resources\Venues\VenueResource;

final class ViewVenue extends PackageViewVenue
{
    #[\Override]
    protected static string $resource = VenueResource::class;
}
