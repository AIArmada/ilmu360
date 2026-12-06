<?php

declare(strict_types=1);

namespace App\Features\Identity\EntryPoints\Filament\Resources\Authz;

use AIArmada\Authz\Facades\Authz;
use AIArmada\FilamentAuthz\Facades\FilamentAuthz;
use AIArmada\FilamentAuthz\Resources\UserResource as BaseUserResource;
use AIArmada\FilamentAuthz\Support\UserAuthzForm;
use AIArmada\FilamentAuthz\Tables\Actions\ImpersonateTableAction;
use App\Features\Identity\EntryPoints\Filament\Resources\Authz\UserResource\Pages\CreateUser;
use App\Features\Identity\EntryPoints\Filament\Resources\Authz\UserResource\Pages\EditUser;
use App\Features\Identity\EntryPoints\Filament\Resources\Authz\UserResource\Pages\ListUsers;
use App\Features\Identity\EntryPoints\Filament\Resources\Authz\UserResource\Pages\ViewUser;
use App\Models\User;
use Filament\Actions;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Ysfkaya\FilamentPhoneInput\Forms\PhoneInput;
use Ysfkaya\FilamentPhoneInput\PhoneInputNumberType;
use Ysfkaya\FilamentPhoneInput\Tables\PhoneColumn;

class UserResource extends BaseUserResource
{
    #[\Override]
    protected static function hasAuthzDirectoryAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && (
            $user->hasGlobalAdminAccess()
            || Authz::userCanInScope($user, 'role.viewAny', null)
            || Authz::userCanInScope($user, 'permission.viewAny', null)
            || Authz::userCanInScope($user, 'settings.manage', null)
        );
    }

    #[\Override]
    protected static function checkAbility(string $action): bool
    {
        $user = auth()->user();

        return $user instanceof User && (
            $user->hasGlobalAdminAccess()
            || Authz::userCanInScope($user, FilamentAuthz::buildPermissionKey('User', $action), null)
        );
    }

    #[\Override]
    public static function canEdit(Model $record): bool
    {
        return parent::canEdit($record) && self::canManageTarget($record);
    }

    #[\Override]
    public static function canDelete(Model $record): bool
    {
        return parent::canDelete($record) && self::canManageTarget($record);
    }

    private static function canManageTarget(Model $record): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && $record instanceof User && $record->canBeManagedBy($actor);
    }

    #[\Override]
    public static function form(Schema $schema): Schema
    {
        return $schema->schema([
            Section::make('User Details')
                ->schema(static::getConfiguredFormFields())
                ->columns(2),
            ...UserAuthzForm::components(),
            Section::make('Protected Scoped Roles')
                ->description('Review protected ownership roles. Ownership can change only through an authorized transfer to another member.')
                ->schema([
                    View::make('filament.resources.authz.user-resource.components.protected-scoped-role-manager'),
                ])
                ->columnSpanFull()
                ->visible(fn (?User $record): bool => $record instanceof User),
            Section::make('Memberships')
                ->schema([
                    View::make('filament.resources.authz.user-resource.components.membership-summary'),
                ])
                ->columnSpanFull()
                ->visible(fn (?User $record): bool => $record instanceof User),
        ]);
    }

    #[\Override]
    public static function table(Table $table): Table
    {
        return parent::table($table)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['roles', 'globalRoles']))
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('email')
                    ->searchable()
                    ->sortable()
                    ->copyable(),
                PhoneColumn::make('phone')
                    ->displayFormat(PhoneInputNumberType::INTERNATIONAL)
                    ->searchable()
                    ->copyable()
                    ->placeholder('-'),
                TextColumn::make('globalRoles.name')
                    ->label('Global Roles')
                    ->badge()
                    ->color('primary')
                    ->searchable(),
                TextColumn::make('created_at')
                    ->since()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->since()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->actions([
                ImpersonateTableAction::make()
                    ->authorize(fn (Model $record): bool => self::canManageTarget($record)),
                Actions\ViewAction::make()
                    ->url(fn (Model $record): string => static::getUrl('view', ['record' => $record])),
                Actions\EditAction::make(),
            ])
            ->bulkActions([
                Actions\DeleteBulkAction::make()
                    ->authorize(fn (): bool => static::hasAuthzDirectoryAccess() && static::checkAbility('delete'))
                    ->before(function (Collection $records): void {
                        abort_unless($records->every(fn (Model $record): bool => static::canDelete($record)), 403);
                    }),
            ]);
    }

    #[\Override]
    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'create' => CreateUser::route('/create'),
            'view' => ViewUser::route('/{record}'),
            'edit' => EditUser::route('/{record}/edit'),
        ];
    }

    /**
     * @return list<Field|PhoneInput>
     */
    protected static function getConfiguredFormFields(): array
    {
        return array_map(
            static fn (Field $component): Field|PhoneInput => match ($component->getName()) {
                'phone' => PhoneInput::make('phone')->initialCountry('MY'),
                'timezone' => $component->helperText('Leave empty to use the application default timezone.'),
                'email_verified_at' => $component instanceof DateTimePicker
                    ? $component->label('Email Verified At')->native(false)->seconds(false)
                    : $component->label('Email Verified At'),
                'phone_verified_at' => $component instanceof DateTimePicker
                    ? $component->label('Phone Verified At')->native(false)->seconds(false)
                    : $component->label('Phone Verified At'),
                default => $component,
            },
            parent::getDefaultFormFields(),
        );
    }
}
