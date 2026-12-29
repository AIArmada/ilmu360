<?php

declare(strict_types=1);

namespace App\Features\Places\EntryPoints\Filament\Resources\Venues;

use AIArmada\FilamentEvents\Resources\VenueResource as PackageVenueResource;
use App\Features\Places\Api\Enums\VenueType;
use App\Features\Places\EntryPoints\Filament\Resources\Venues\Pages\ListVenues;
use App\Features\Places\EntryPoints\Filament\Resources\Venues\Pages\ViewVenue;
use Filament\Tables;

final class VenueResource extends PackageVenueResource
{
    #[\Override]
    public static function getPages(): array
    {
        return [
            'index' => ListVenues::route('/'),
            'view' => ViewVenue::route('/{record}'),
        ];
    }

    /**
     * @return array<int, Tables\Columns\Column>
     */
    #[\Override]
    protected static function getTableColumns(): array
    {
        $columns = parent::getTableColumns();

        foreach ($columns as $column) {
            if ($column instanceof Tables\Columns\TextColumn && $column->getName() === 'status') {
                $column->color(static fn (mixed $state): string => match ($state) {
                    'verified' => 'success',
                    'pending' => 'warning',
                    'rejected' => 'danger',
                    default => 'gray',
                });
            }
        }

        return $columns;
    }

    /**
     * @return array<int, Tables\Filters\BaseFilter>
     */
    #[\Override]
    protected static function getTableFilters(): array
    {
        return [
            Tables\Filters\SelectFilter::make('venue_type')
                ->options(collect(VenueType::cases())
                    ->mapWithKeys(fn (VenueType $venueType): array => [$venueType->value => $venueType->getLabel()])
                    ->all()),
            Tables\Filters\SelectFilter::make('status')
                ->options([
                    'pending' => 'Pending',
                    'verified' => 'Verified',
                    'rejected' => 'Rejected',
                    'inactive' => 'Inactive',
                ]),
        ];
    }
}
