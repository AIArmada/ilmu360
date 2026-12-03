<?php

namespace App\Features\Ai\EntryPoints\Filament\Resources\AiModelPricings\Tables;

use App\Features\Ai\Actions\DeleteAiModelPricingsAction;
use App\Features\Ai\Models\AiModelPricing;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Collection;

class AiModelPricingsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->deferLoading()
            ->columns([
                TextColumn::make('provider')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('model_pattern')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('operation')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => str($state)->replace('_', ' ')->headline()->toString())
                    ->sortable(),

                TextColumn::make('tier')
                    ->placeholder('Default')
                    ->sortable(),

                TextColumn::make('priority')
                    ->numeric()
                    ->sortable(),

                TextColumn::make('status')
                    ->badge()
                    ->sortable(),

                TextColumn::make('input_per_million')
                    ->label('Input/M')
                    ->money('USD')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('output_per_million')
                    ->label('Output/M')
                    ->money('USD')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('per_request')
                    ->money('USD')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('per_image')
                    ->money('USD')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('provider')
                    ->options(fn (): array => self::filterOptions('provider')),

                SelectFilter::make('operation')
                    ->options(fn (): array => self::filterOptions('operation')),

                SelectFilter::make('status')
                    ->options([
                        'active' => 'Active',
                        'inactive' => 'Inactive',
                    ]),
            ])
            ->defaultSort('priority', 'asc')
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->authorizeIndividualRecords('delete')
                        ->using(function (Collection $records): void {
                            app(DeleteAiModelPricingsAction::class)->handle(array_values($records->map(static fn (AiModelPricing $record): string => (string) $record->getKey())->all()));
                        }),
                ]),
            ]);
    }

    /** @return array<string, string> */
    public static function filterOptions(string $column): array
    {
        if (! in_array($column, ['provider', 'operation'], true)) {
            throw new \InvalidArgumentException('Unsupported AI pricing filter.');
        }

        return once(static fn (): array => AiModelPricing::query()
            ->whereNotNull($column)
            ->distinct()
            ->orderBy($column)
            ->pluck($column, $column)
            ->mapWithKeys(static fn (string $value, string $key): array => [
                $key => $column === 'operation'
                    ? str($value)->replace('_', ' ')->headline()->toString()
                    : $value,
            ])
            ->all());
    }
}
