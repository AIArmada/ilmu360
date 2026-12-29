<?php

declare(strict_types=1);

namespace App\Features\Places\EntryPoints\Filament\Resources\Venues\Pages;

use AIArmada\FilamentEvents\Resources\VenueResource\Pages\ListVenues as PackageListVenues;
use App\Features\Places\EntryPoints\Filament\Resources\Venues\VenueResource;

final class ListVenues extends PackageListVenues
{
    #[\Override]
    protected static string $resource = VenueResource::class;
}
