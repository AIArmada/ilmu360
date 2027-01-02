<?php

namespace App\Features\Institutions\EntryPoints\Filament\Urus\Resources\Institutions;

use App\Features\Institutions\EntryPoints\Filament\Resources\Institutions\RelationManagers\DonationChannelsRelationManager;
use App\Features\Institutions\EntryPoints\Filament\Resources\Institutions\RelationManagers\EventsRelationManager;
use App\Features\Institutions\EntryPoints\Filament\Resources\Institutions\RelationManagers\MemberInvitationsRelationManager;
use App\Features\Institutions\EntryPoints\Filament\Resources\Institutions\RelationManagers\MembersRelationManager;
use App\Features\Institutions\EntryPoints\Filament\Resources\Institutions\Schemas\InstitutionForm;
use App\Features\Institutions\EntryPoints\Filament\Resources\Institutions\Schemas\InstitutionInfolist;
use App\Features\Institutions\EntryPoints\Filament\Resources\Institutions\Tables\InstitutionsTable;
use App\Features\Institutions\EntryPoints\Filament\Urus\Resources\Institutions\Pages\EditInstitution;
use App\Features\Institutions\EntryPoints\Filament\Urus\Resources\Institutions\Pages\ListInstitutions;
use App\Features\Institutions\EntryPoints\Filament\Urus\Resources\Institutions\Pages\ViewInstitution;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Api\MemberSubjectType;
use App\Models\User;
use App\Platform\Admin\Filament\UrusTenantContext;
use App\Platform\Auditing\AuditsRelationManager;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class InstitutionResource extends Resource
{
    #[\Override]
    protected static ?string $model = Institution::class;

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingLibrary;

    #[\Override]
    protected static ?string $recordTitleAttribute = 'name';

    #[\Override]
    protected static ?string $navigationLabel = 'Institutions';

    #[\Override]
    protected static ?string $navigationParentItem = 'Events';

    #[\Override]
    protected static ?int $navigationSort = 20;

    #[\Override]
    protected static ?string $slug = 'institutions';

    #[\Override]
    public static function form(Schema $schema): Schema
    {
        return InstitutionForm::configure($schema);
    }

    #[\Override]
    public static function infolist(Schema $schema): Schema
    {
        return InstitutionInfolist::configure($schema);
    }

    #[\Override]
    public static function table(Table $table): Table
    {
        return InstitutionsTable::configure($table)
            ->toolbarActions([]);
    }

    /**
     * @return Builder<Institution>
     */
    #[\Override]
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<Institution> $query */
        $query = parent::getEloquentQuery();
        $context = app(UrusTenantContext::class);

        if (! $context->isUrusPanel()) {
            return $query;
        }

        $subjectId = $context->selectedId();

        if (! $context->isSelected(MemberSubjectType::Institution) || $subjectId === null || ! $context->canAccessTenant()) {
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
        $actor = auth()->user();

        return [
            EventsRelationManager::class,
            ...($actor instanceof User && $actor->canPublishDirectoryUpdates() ? ['donation_channels' => DonationChannelsRelationManager::class] : []),
            MembersRelationManager::class,
            'member_invitations' => MemberInvitationsRelationManager::class,
            AuditsRelationManager::class,
        ];
    }

    #[\Override]
    public static function getPages(): array
    {
        return [
            'index' => ListInstitutions::route('/'),
            'view' => ViewInstitution::route('/{record}'),
            'edit' => EditInstitution::route('/{record}/edit'),
        ];
    }
}
