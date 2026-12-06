<?php

declare(strict_types=1);

namespace App\Features\Places\EntryPoints\Filament\Resources\Venues\RelationManagers;

use App\Features\Places\Api\SpaceWorkflow;
use App\Features\Places\EntryPoints\Filament\Resources\Spaces\Schemas\SpaceForm;
use App\Features\Places\Models\Space;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

final class SpacesRelationManager extends RelationManager
{
    #[\Override]
    protected static string $relationship = 'spaces';

    public function form(Schema $schema): Schema
    {
        return SpaceForm::configure(
            $schema,
            includeInstitutions: false,
            venueId: (string) $this->getOwnerRecord()->getKey(),
        );
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('space_type')->badge()->sortable(),
                TextColumn::make('capacity')->numeric()->sortable()->placeholder('-'),
                TextColumn::make('status')->badge()->sortable(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->using(function (array $data): Space {
                        $spaceId = app(SpaceWorkflow::class)->saveFromAdmin([
                            ...$data,
                            'venue_id' => (string) $this->getOwnerRecord()->getKey(),
                        ], (string) Filament::auth()->id());

                        return Space::query()->findOrFail($spaceId);
                    }),
            ])
            ->recordActions([
                EditAction::make()
                    ->using(function (array $data, Space $record): Space {
                        $spaceId = app(SpaceWorkflow::class)->saveFromAdmin($data, (string) Filament::auth()->id(), (string) $record->getKey());

                        return Space::query()->findOrFail($spaceId);
                    }),
                DeleteAction::make()
                    ->action(function (DeleteAction $action, Space $record): void {
                        app(SpaceWorkflow::class)->delete([(string) $record->getKey()], (string) Filament::auth()->id());

                        $action->success();
                    }),
            ]);
    }
}
