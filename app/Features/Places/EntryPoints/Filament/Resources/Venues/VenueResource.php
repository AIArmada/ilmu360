<?php

declare(strict_types=1);

namespace App\Features\Places\EntryPoints\Filament\Resources\Venues;

use AIArmada\Events\Features\Venues\Models\Venue;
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
        return [
            Tables\Columns\TextColumn::make('name')
                ->searchable(),
            Tables\Columns\TextColumn::make('venue_type')
                ->badge(),
            Tables\Columns\TextColumn::make('city')
                ->state(static fn (Venue $record): ?string => self::address($record)?->city),
            Tables\Columns\TextColumn::make('state')
                ->state(static fn (Venue $record): ?string => self::address($record)?->state),
            Tables\Columns\TextColumn::make('country_code')
                ->label('Country')
                ->state(static fn (Venue $record): ?string => self::address($record)?->country_code),
            Tables\Columns\TextColumn::make('status')
                ->badge()
                ->color(fn (mixed $state): string => match ((string) $state) {
                    'verified' => 'success',
                    'pending' => 'warning',
                    'rejected' => 'danger',
                    'inactive' => 'gray',
                    default => 'gray',
                }),
            Tables\Columns\TextColumn::make('created_at')
                ->dateTime(),
        ];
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
