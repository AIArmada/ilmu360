<?php

namespace App\Features\Persons\EntryPoints\Filament\Urus\Resources\Persons;

use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Persons\EntryPoints\Filament\Resources\Persons\PersonResource as AdminPersonResource;
use App\Features\Persons\EntryPoints\Filament\Resources\Persons\RelationManagers\MemberInvitationsRelationManager;
use App\Features\Persons\EntryPoints\Filament\Resources\Persons\RelationManagers\MembersRelationManager;
use App\Features\Persons\EntryPoints\Filament\Urus\Resources\Persons\Pages\EditPerson;
use App\Features\Persons\EntryPoints\Filament\Urus\Resources\Persons\Pages\ListPersons;
use App\Features\Persons\EntryPoints\Filament\Urus\Resources\Persons\Pages\ViewPerson;
use App\Features\Persons\Models\Person;
use App\Platform\Admin\Filament\RelationManagers\EventRecordsRelationManager;
use App\Platform\Admin\Filament\UrusTenantContext;
use App\Platform\Auditing\AuditsRelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class PersonResource extends AdminPersonResource
{
    #[\Override]
    protected static string|UnitEnum|null $navigationGroup = 'Directory';

    #[\Override]
    protected static ?int $navigationSort = 30;

    #[\Override]
    protected static ?string $slug = 'persons';

    #[\Override]
    public static function table(Table $table): Table
    {
        return parent::table($table)
            ->toolbarActions([]);
    }

    /**
     * @return Builder<Person>
     */
    #[\Override]
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<Person> $query */
        $query = parent::getEloquentQuery();
        $context = app(UrusTenantContext::class);

        if (! $context->isUrusPanel()) {
            return $query;
        }

        $subjectId = $context->selectedId();

        if (! $context->isSelected(MemberSubjectType::Person) || $subjectId === null || ! $context->canAccessTenant()) {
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
            'index' => ListPersons::route('/'),
            'view' => ViewPerson::route('/{record}'),
            'edit' => EditPerson::route('/{record}/edit'),
        ];
    }
}
