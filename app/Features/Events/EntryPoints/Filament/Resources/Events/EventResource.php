<?php

declare(strict_types=1);

namespace App\Features\Events\EntryPoints\Filament\Resources\Events;

use AIArmada\Events\Contracts\EventCloneService;
use App\Features\Events\Api\EventFormatPresenter;
use App\Features\Events\Api\EventVisibilityPresenter;
use App\Features\Events\Api\EventVisibilityPolicy;
use AIArmada\Events\Data\RegistrationMode;
use AIArmada\FilamentEvents\Resources\EventResource as PackageEventResource;
use AIArmada\Ticketing\Data\PricingMode;
use AIArmada\Events\Data\EventFormat;
use AIArmada\Events\Data\EventVisibility;
use App\Features\Events\Api\EventAuthoring;
use App\Features\Events\EntryPoints\Filament\Resources\Events\Pages\CreateEvent;
use App\Features\Events\EntryPoints\Filament\Resources\Events\Pages\EditEvent;
use App\Features\Events\EntryPoints\Filament\Resources\Events\Pages\ListEvents;
use App\Features\Events\EntryPoints\Filament\Resources\Events\Pages\ViewEvent;
use App\Features\Events\EntryPoints\Filament\Support\EventModerationActions;
use App\Features\Events\Models\Event;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\CodeEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Icons\Heroicon;
use Filament\Tables;
use Filament\Tables\Table;

final class EventResource extends PackageEventResource
{
    #[\Override]
    protected static ?string $model = Event::class;

    #[\Override]
    protected static ?string $slug = 'events';

    public static function getModel(): string
    {
        return Event::class;
    }

    protected static function getFormSections(): array
    {
        return [
            Section::make('Basic Details')
                ->schema([
                    TextInput::make('title')
                        ->required()
                        ->maxLength(255),
                    Textarea::make('description')
                        ->rows(5),
                ])
                ->columns(2),
            ...self::configuredFormExtensions(),
            Section::make('Lifecycle')
                ->schema([
                    Select::make('status')
                        ->options(static fn (): array => self::getStatusOptions())
                        ->default('draft')
                        ->hiddenOn('edit')
                        ->required(),
                    Select::make('visibility')
                        ->options(collect(EventVisibilityPolicy::cases())->mapWithKeys(fn (EventVisibility $visibility): array => [
                            $visibility->value => EventVisibilityPresenter::label($visibility),
                        ])->all())
                        ->default(EventVisibility::Public->value)
                        ->hiddenOn('edit')
                        ->required(),
                    Select::make('event_format')
                        ->options(collect(EventFormat::cases())->mapWithKeys(fn (EventFormat $format): array => [
                            $format->value => EventFormatPresenter::label($format),
                        ])->all())
                        ->default(EventFormat::InPerson->value)
                        ->required(),
                ])
                ->columns(3),
            Section::make('Pricing & Registration')
                ->schema([
                    Select::make('pricing_mode')
                        ->options(PricingMode::options())
                        ->placeholder('Derive from ticket types'),
                    Select::make('registration_mode')
                        ->options(RegistrationMode::options())
                        ->default(fn (): mixed => app(EventAuthoring::class)->adminFormDefaults()['registration_mode'] ?? null),
                    Select::make('issue_passes_for_free')
                        ->label('Issue passes for free registrations')
                        ->nullable()
                        ->options([
                            1 => 'Issue passes',
                            0 => 'Do not issue passes',
                        ])
                        ->placeholder('Inherit from parent/config')
                        ->helperText('Leave blank to use the configured or inherited default.'),
                ])
                ->columns(2),
        ];
    }

    protected static function getInfolistSections(): array
    {
        return [
            Section::make('Identity')
                ->schema([
                    TextEntry::make('title'),
                    TextEntry::make('slug'),
                    TextEntry::make('summary'),
                    TextEntry::make('description'),
                    TextEntry::make('type'),
                ])
                ->columns(2),
            Section::make('Lifecycle')
                ->schema([
                    TextEntry::make('status')->badge(),
                    TextEntry::make('visibility')
                        ->badge()
                        ->formatStateUsing(fn (mixed $state): string => self::extractString($state)),
                    TextEntry::make('event_format')
                        ->badge()
                        ->state(fn (Event $record): ?string => $record->delivery_mode)
                        ->formatStateUsing(fn (mixed $state): string => self::eventFormatLabel($state)),
                    TextEntry::make('published_at')->dateTime(),
                    TextEntry::make('cancelled_at')->dateTime(),
                    TextEntry::make('postponed_at')->dateTime(),
                    TextEntry::make('archived_at')->dateTime(),
                    TextEntry::make('completed_at')->dateTime(),
                    TextEntry::make('last_state_change_at')->dateTime()->label('Last Status Change'),
                ])
                ->columns(2),
            Section::make('Ownership')
                ->schema([
                    TextEntry::make('owner_type'),
                    TextEntry::make('owner_id'),
                ])
                ->columns(2),
            Section::make('Metadata')
                ->schema([
                    CodeEntry::make('metadata')
                        ->visible(fn (?array $state): bool => ! empty($state)),
                ]),
        ];
    }

    #[\Override]
    public static function table(Table $table): Table
    {
        return $table
            ->columns(self::getTableColumns())
            ->filters(self::getTableFilters())
            ->headerActions(self::getTableHeaderActions())
            ->recordActions(self::getEventRecordActions());
    }

    protected static function getTableColumns(): array
    {
        return [
            Tables\Columns\TextColumn::make('title')
                ->searchable(),
            Tables\Columns\TextColumn::make('status')
                ->badge()
                ->color(fn (mixed $state): string|array|null => $state instanceof HasColor ? $state->getColor() : 'gray'),
            Tables\Columns\TextColumn::make('visibility')
                ->badge()
                ->formatStateUsing(fn (mixed $state): string => self::extractString($state))
                ->color(fn (mixed $state): string => match (self::extractString($state)) {
                    'public' => 'success',
                    'unlisted' => 'warning',
                    'private' => 'danger',
                    default => 'gray',
                }),
            Tables\Columns\TextColumn::make('event_format')
                ->badge()
                ->state(fn (Event $record): ?string => $record->delivery_mode)
                ->formatStateUsing(fn (mixed $state): string => self::eventFormatLabel($state))
                ->color(fn (mixed $state): string => match (self::extractString($state)) {
                    'in_person' => 'info',
                    'online' => 'success',
                    'hybrid' => 'warning',
                    default => 'gray',
                }),
            Tables\Columns\TextColumn::make('occurrences_count')
                ->label('Occurrences')
                ->counts('occurrences'),
            Tables\Columns\TextColumn::make('published_at')
                ->dateTime()
                ->sortable(),
            Tables\Columns\TextColumn::make('last_state_change_at')
                ->dateTime()
                ->label('Last Status Change')
                ->sortable(),
            Tables\Columns\TextColumn::make('updated_at')
                ->dateTime()
                ->sortable(),
        ];
    }

    protected static function getTableFilters(): array
    {
        return [
            Tables\Filters\SelectFilter::make('status')
                ->options(static fn (): array => self::getStatusOptions()),
            Tables\Filters\SelectFilter::make('visibility')
                ->options(self::eventVisibilityOptions()),
            Tables\Filters\SelectFilter::make('event_format')
                ->attribute('delivery_mode')
                ->options(self::eventFormatOptions()),
        ];
    }

    /**
     * @return array<int, Action|ActionGroup>
     */
    private static function getEventRecordActions(): array
    {
        return [
            ViewAction::make(),
            EditAction::make(),
            ActionGroup::make([
                EventModerationActions::approveAction(),
                EventModerationActions::requestChangesAction(),
                EventModerationActions::rejectAction(),
                EventModerationActions::cancelAction(),
                EventModerationActions::remoderateAction(),
                EventModerationActions::reconsiderAction(),
                EventModerationActions::revertToDraftAction(),
                EventModerationActions::returnToPendingAction(),
            ])
                ->label('Moderate')
                ->icon(Heroicon::OutlinedShieldCheck)
                ->color('warning')
                ->visible(static fn (Event $record): bool => auth()->user()?->can('moderate', $record) ?? false),
            Action::make('clone')
                ->label('Clone')
                ->icon('heroicon-o-document-duplicate')
                ->color('gray')
                ->action(function (Event $record): void {
                    $cloneId = app(EventCloneService::class)->cloneEvent((string) $record->getKey(), [
                        'clone_occurrences' => false,
                    ]);

                    redirect(self::getUrl('edit', ['record' => $cloneId]));
                })
                ->requiresConfirmation(),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEvents::route('/'),
            'create' => CreateEvent::route('/create'),
            'view' => ViewEvent::route('/{record}'),
            'edit' => EditEvent::route('/{record}/edit'),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function eventFormatOptions(): array
    {
        return collect(EventFormat::cases())
            ->mapWithKeys(fn (EventFormat $format): array => [$format->value => EventFormatPresenter::label($format)])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private static function eventVisibilityOptions(): array
    {
        return collect(EventVisibilityPolicy::cases())
            ->mapWithKeys(fn (EventVisibility $visibility): array => [$visibility->value => EventVisibilityPresenter::label($visibility)])
            ->all();
    }

    private static function eventFormatLabel(mixed $value): string
    {
        $format = EventFormat::tryFrom(self::extractString($value));

        return EventFormatPresenter::label($format) ?? self::extractString($value);
    }
}
