<?php

namespace App\Features\References\EntryPoints\Filament\Urus\Resources\References;

use App\Features\Membership\Api\MemberSubjectType;
use App\Features\References\EntryPoints\Filament\Resources\References\ReferenceResource as AdminReferenceResource;
use App\Features\References\EntryPoints\Filament\Resources\References\RelationManagers\MemberInvitationsRelationManager;
use App\Features\References\EntryPoints\Filament\Resources\References\RelationManagers\MembersRelationManager;
use App\Features\References\EntryPoints\Filament\Urus\Resources\References\Pages\EditReference;
use App\Features\References\EntryPoints\Filament\Urus\Resources\References\Pages\ListReferences;
use App\Features\References\Models\Reference;
use App\Platform\Admin\Filament\RelationManagers\EventRecordsRelationManager;
use App\Platform\Admin\Filament\UrusTenantContext;
use App\Platform\Auditing\AuditsRelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class ReferenceResource extends AdminReferenceResource
{
    #[\Override]
    protected static string|UnitEnum|null $navigationGroup = 'Directory';

    #[\Override]
    protected static ?int $navigationSort = 40;

    #[\Override]
    protected static ?string $slug = 'references';

    #[\Override]
    public static function table(Table $table): Table
    {
        return parent::table($table)
            ->toolbarActions([]);
    }

    /**
     * @return Builder<Reference>
     */
    #[\Override]
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<Reference> $query */
        $query = parent::getEloquentQuery();
        $context = app(UrusTenantContext::class);

        if (! $context->isUrusPanel()) {
            return $query;
        }

        $subjectId = $context->selectedId();

        if (! $context->isSelected(MemberSubjectType::Reference) || $subjectId === null || ! $context->canAccessTenant()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereKey($subjectId);
    }

    #[\Override]
    public static function canCreate(): bool
    {
        return false;
    }

    #[\Override]
    public static function getRelations(): array
    {
        return [
            EventRecordsRelationManager::class,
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
            'edit' => EditReference::route('/{record}/edit'),
        ];
    }
}
