<?php

namespace App\Features\Persons\EntryPoints\Filament\Resources\Persons\Tables;

use AIArmada\Engagement\Enums\FollowStatus;
use AIArmada\FilamentPersons\Resources\PersonResource\Tables\PersonsTable as PackagePersonsTable;
use App\Features\Persons\Api\PersonWorkflow;
use App\Features\Persons\Api\SpeakerStatus;
use App\Features\Persons\Models\Person;
use App\Models\User;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

class PersonsTable
{
    public static function configure(Table $table): Table
    {
        $table = $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with('media')
                ->withCount(['follows as followers_count' => fn (Builder $followQuery): Builder => $followQuery->where('status', FollowStatus::Active)]))
            ->columns([
                SpatieMediaLibraryImageColumn::make('avatar')
                    ->label('Avatar')
                    ->collection('avatar')
                    ->conversion('thumb')
                    ->circular()
                    ->size(48)
                    ->defaultImageUrl(fn (Person $record): string => $record->default_avatar_url),
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('followers_count')
                    ->label('Followers')
                    ->state(fn (Person $record): int => (int) $record->getAttribute('followers_count'))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query
                        ->orderBy('followers_count', match ($direction) {
                            'asc' => 'asc',
                            'desc' => 'desc',
                            default => throw new \InvalidArgumentException('Invalid sort direction.'),
                        })),
                TextColumn::make('status')
                    ->badge()
                    ->sortable(),
                TextColumn::make('speaker_status')
                    ->label('Speaker')
                    ->badge()
                    ->sortable()
                    ->toggleable(),
                PackagePersonsTable::featuredColumn(),
                TextColumn::make('email')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('phone')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        'pending' => 'Pending',
                        'verified' => 'Verified',
                        'rejected' => 'Rejected',
                        'inactive' => 'Inactive',
                    ]),
                SelectFilter::make('speaker_status')
                    ->label('Speaker')
                    ->options(SpeakerStatus::class)
                    ->placeholder('All'),
                PackagePersonsTable::featuredFilter(),
                SelectFilter::make('avatar')
                    ->label('Avatar')
                    ->options([
                        'has' => 'With avatar',
                        'missing' => 'Without avatar',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'has' => $query->whereHas('media', fn (Builder $mediaQuery): Builder => $mediaQuery->where('collection_name', 'avatar')),
                        'missing' => $query->whereDoesntHave('media', fn (Builder $mediaQuery): Builder => $mediaQuery->where('collection_name', 'avatar')),
                        default => $query,
                    }),
                SelectFilter::make('profile')
                    ->label('Profile image')
                    ->options([
                        'has' => 'With profile image',
                        'missing' => 'Without profile image',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'has' => $query->whereHas('media', fn (Builder $mediaQuery): Builder => $mediaQuery->where('collection_name', 'profile')),
                        'missing' => $query->whereDoesntHave('media', fn (Builder $mediaQuery): Builder => $mediaQuery->where('collection_name', 'profile')),
                        default => $query,
                    }),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->authorizeIndividualRecords('delete')
                        ->action(function (DeleteBulkAction $action, Collection $records): void {
                            app(PersonWorkflow::class)->delete(
                                array_values($records
                                    ->map(static fn (Model $person): string => (string) $person->getKey())
                                    ->all()),
                            );

                            $action->success();
                        }),
                ]),
            ]);

        return PackagePersonsTable::applyFeaturedOrdering($table)
            ->authorizeReorder(fn (): bool => auth()->user() instanceof User && auth()->user()->hasGlobalAdminAccess());
    }
}
