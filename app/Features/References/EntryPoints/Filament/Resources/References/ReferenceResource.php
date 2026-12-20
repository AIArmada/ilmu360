<?php

declare(strict_types=1);

namespace App\Features\References\EntryPoints\Filament\Resources\References;

use App\Features\Events\Api\Filament\AdminEventsRelationManager;
use App\Features\References\EntryPoints\Filament\Resources\References\Pages\CreateReference;
use App\Features\References\EntryPoints\Filament\Resources\References\Pages\EditReference;
use App\Features\References\EntryPoints\Filament\Resources\References\Pages\ListReferences;
use App\Features\References\EntryPoints\Filament\Resources\References\RelationManagers\MemberInvitationsRelationManager;
use App\Features\References\EntryPoints\Filament\Resources\References\RelationManagers\MembersRelationManager;
use App\Features\References\EntryPoints\Filament\Resources\References\Schemas\ReferenceForm;
use App\Features\References\EntryPoints\Filament\Resources\References\Tables\ReferencesTable;
use App\Features\References\Models\Reference;
use App\Platform\Auditing\AuditsRelationManager;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class ReferenceResource extends Resource
{
    #[\Override]
    protected static ?string $model = Reference::class;

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    #[\Override]
    protected static string|UnitEnum|null $navigationGroup = 'Directory';

    #[\Override]
    protected static ?string $recordTitleAttribute = 'title';

    /**
     * @return Builder<Reference>
     */
    #[\Override]
    public static function getEloquentQuery(): Builder
    {
        return Reference::query()->withoutOwnerScope();
    }

    #[\Override]
    public static function form(Schema $schema): Schema
    {
        return ReferenceForm::configure($schema);
    }

    #[\Override]
    public static function table(Table $table): Table
    {
        return ReferencesTable::configure($table);
    }

    #[\Override]
    public static function getRelations(): array
    {
        return [
            app(AdminEventsRelationManager::class)->relationManager(),
            MembersRelationManager::class,
            MemberInvitationsRelationManager::class,
            AuditsRelationManager::class,
        ];
    }

    #[\Override]
    public static function getPages(): array
    {
        return [
            'index' => ListReferences::route('/'),
            'create' => CreateReference::route('/create'),
            'edit' => EditReference::route('/{record}/edit'),
        ];
    }
}
