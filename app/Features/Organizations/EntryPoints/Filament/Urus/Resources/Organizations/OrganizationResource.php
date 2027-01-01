<?php

declare(strict_types=1);

namespace App\Features\Organizations\EntryPoints\Filament\Urus\Resources\Organizations;

use AIArmada\FilamentOrganizations\Resources\OrganizationResource\RelationManagers\ApplicationsRelationManager;
use AIArmada\FilamentOrganizations\Resources\OrganizationResource\RelationManagers\InvitationsRelationManager;
use AIArmada\FilamentOrganizations\Resources\OrganizationResource\RelationManagers\MembersRelationManager;
use AIArmada\Organizations\Models\Organization;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Organizations\Api\OrganizationAccess;
use App\Features\Organizations\EntryPoints\Filament\Urus\Resources\Organizations\Pages\EditOrganization;
use App\Features\Organizations\EntryPoints\Filament\Urus\Resources\Organizations\Pages\ListOrganizations;
use App\Features\Organizations\EntryPoints\Filament\Urus\Resources\Organizations\Pages\ViewOrganization;
use App\Models\User;
use App\Platform\Admin\Filament\UrusTenantContext;
use BackedEnum;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class OrganizationResource extends Resource
{
    #[\Override]
    protected static ?string $model = Organization::class;

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    #[\Override]
    protected static ?string $recordTitleAttribute = 'name';

    #[\Override]
    protected static ?string $slug = 'organization';

    #[\Override]
    protected static ?string $navigationLabel = 'Organization';

    #[\Override]
    protected static ?int $navigationSort = 15;

    #[\Override]
    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->required()
                ->maxLength(255),
            TextInput::make('slug')
                ->maxLength(255)
                ->disabled()
                ->unique(ignoreRecord: true),
            Textarea::make('description')
                ->rows(5)
                ->columnSpanFull(),
        ]);
    }

    #[\Override]
    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            \Filament\Infolists\Components\TextEntry::make('name'),
            \Filament\Infolists\Components\TextEntry::make('slug'),
            \Filament\Infolists\Components\TextEntry::make('status')->badge(),
            \Filament\Infolists\Components\TextEntry::make('visibility')->badge(),
            \Filament\Infolists\Components\TextEntry::make('description')->columnSpanFull(),
        ]);
    }

    #[\Override]
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('slug'),
                TextColumn::make('status')->badge(),
                TextColumn::make('visibility')->badge(),
                TextColumn::make('members_count')->counts('members')->label('Members'),
            ])
            ->defaultSort('name');
    }

    /**
     * @return Builder<Organization>
     */
    #[\Override]
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<Organization> $query */
        $query = parent::getEloquentQuery();
        $context = app(UrusTenantContext::class);

        if (! $context->isUrusPanel()) {
            return $query;
        }

        $subjectId = $context->selectedId();

        if (! $context->isSelected(MemberSubjectType::Organization) || $subjectId === null || ! $context->canAccessTenant()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereKey($subjectId);
    }

    #[\Override]
    public static function canViewAny(): bool
    {
        $context = app(UrusTenantContext::class);
        $user = auth()->user();

        return $user instanceof User
            && $context->selectedType() === MemberSubjectType::Organization
            && $context->canAccessFor($user);
    }

    #[\Override]
    public static function canCreate(): bool
    {
        return false;
    }

    #[\Override]
    public static function canView(Model $record): bool
    {
        return $record instanceof Organization
            && self::canOnSelectedOrganization($record, 'organization.view');
    }

    #[\Override]
    public static function canEdit(Model $record): bool
    {
        return $record instanceof Organization
            && self::canOnSelectedOrganization($record, 'organization.update');
    }

    #[\Override]
    public static function canDelete(Model $record): bool
    {
        return false;
    }

    /**
     * @return list<class-string>
     */
    #[\Override]
    public static function getRelations(): array
    {
        return [
            MembersRelationManager::class,
            InvitationsRelationManager::class,
            ApplicationsRelationManager::class,
        ];
    }

    /**
     * @return array<string, \Filament\Resources\Pages\PageRegistration>
     */
    #[\Override]
    public static function getPages(): array
    {
        return [
            'index' => ListOrganizations::route('/'),
            'view' => ViewOrganization::route('/{record}'),
            'edit' => EditOrganization::route('/{record}/edit'),
        ];
    }

    private static function canOnSelectedOrganization(Organization $organization, string $ability): bool
    {
        $context = app(UrusTenantContext::class);
        $user = auth()->user();
        $subjectId = (string) $organization->getKey();

        if (! $user instanceof User || ! $context->isSelected(MemberSubjectType::Organization, $subjectId)) {
            return false;
        }

        return app(OrganizationAccess::class)->can((string) $user->getKey(), $subjectId, $ability);
    }
}
