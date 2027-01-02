<?php

declare(strict_types=1);

namespace App\Features\Organizations\EntryPoints\Filament\Urus\Pages;

use AIArmada\Events\Data\EventFormat;
use AIArmada\Events\Data\EventVisibility;
use AIArmada\Events\Data\RegistrationMode;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Organizations\Models\Organization;
use AIArmada\Ticketing\Data\PricingMode;
use App\Features\Events\Api\Data\EventChangeConfirmation;
use App\Features\Events\Api\EventCategoryCatalog;
use App\Features\Events\EntryPoints\Filament\Resources\Events\EventResource;
use App\Features\Events\Exceptions\EventChangeReviewRequiredException;
use App\Features\Events\Models\Event;
use App\Features\Events\Services\EventChangeCoordinator;
use App\Features\Organizations\Api\OrganizationAccess;
use App\Features\Organizations\Api\OrganizationEventCreator;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;

final class OrganizationWorkspace extends Page implements HasTable
{
    use InteractsWithTable;

    #[\Override]
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    #[\Override]
    protected static ?string $navigationLabel = 'Organization Workspace';

    #[\Override]
    protected static ?string $title = 'Organization Workspace';

    #[\Override]
    protected static ?string $slug = 'workspace';

    #[\Override]
    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public string $organizationId = '';

    private ?bool $canCreateOrganizationEventCache = null;

    public function mount(): void
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        $context = app(\App\Platform\Admin\Filament\UrusTenantContext::class);
        $tenant = $context->tenant();

        abort_unless(
            $tenant instanceof \App\Platform\Admin\Filament\UrusTenant
                && $tenant->subjectType() === \App\Features\Membership\Api\MemberSubjectType::Organization,
            404,
        );

        $summary = app(OrganizationAccess::class)->findForAccount((string) $user->getKey(), $tenant->subjectId());
        abort_unless($summary !== null, 404);

        $this->organizationId = $summary->id;

        abort_unless(
            app(OrganizationAccess::class)->can((string) $user->getKey(), $this->organizationId, 'organization.view'),
            403,
        );
    }

    #[\Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->eventsQuery())
            ->columns([
                TextColumn::make('title')->searchable()->sortable()->wrap(),
                TextColumn::make('status')->badge(),
                TextColumn::make('visibility')->badge(),
                TextColumn::make('starts_at')
                    ->dateTime()
                    ->sortable(query: static function (Builder $query, string $direction): Builder {
                        $eventTable = (new Event)->getTable();
                        $occurrenceTable = (new EventOccurrence)->getTable();
                        $sortDirection = $direction === 'desc' ? 'desc' : 'asc';

                        $subquery = EventOccurrence::query()
                            ->withoutGlobalScopes()
                            ->select("{$occurrenceTable}.starts_at")
                            ->whereColumn("{$occurrenceTable}.event_id", "{$eventTable}.id")
                            ->whereRaw(<<<'SQL'
                                (
                                    (
                                        events.status = 'approved'
                                        AND events.visibility IN ('public', 'unlisted')
                                        AND event_occurrences.status IN ('scheduled', 'published', 'live', 'delayed', 'postponed', 'rescheduled', 'cancelled', 'completed')
                                        AND event_occurrences.visibility IN ('public', 'unlisted')
                                    )
                                    OR (
                                        NOT (events.status = 'approved' AND events.visibility IN ('public', 'unlisted'))
                                        AND event_occurrences.status NOT IN ('draft', 'archived')
                                    )
                                )
                                AND (
                                    ((events.metadata -> 'public_submission_group' ->> 'key') IS NULL)
                                    OR (
                                        event_occurrences.starts_at >= ?
                                        AND event_occurrences.status IN ('scheduled', 'published', 'live', 'delayed', 'postponed', 'rescheduled')
                                    )
                                )
                                SQL, [now()])
                            ->orderByRaw(<<<'SQL'
                                CASE
                                    WHEN event_occurrences.starts_at >= ?
                                        AND (
                                            (
                                                (
                                                    ((events.metadata -> 'public_submission_group' ->> 'key') IS NOT NULL)
                                                    OR (events.status = 'approved' AND events.visibility IN ('public', 'unlisted'))
                                                )
                                                AND event_occurrences.status IN ('scheduled', 'published', 'live', 'delayed', 'postponed', 'rescheduled')
                                            )
                                            OR (
                                                NOT (
                                                    ((events.metadata -> 'public_submission_group' ->> 'key') IS NOT NULL)
                                                    OR (events.status = 'approved' AND events.visibility IN ('public', 'unlisted'))
                                                )
                                                AND event_occurrences.status IN ('scheduled', 'published', 'live', 'delayed', 'postponed', 'rescheduled', 'cancelled', 'completed')
                                            )
                                        )
                                    THEN 0
                                    ELSE 1
                                END,
                                event_occurrences.starts_at ASC,
                                event_occurrences.created_at ASC,
                                event_occurrences.id ASC
                                SQL, [now()])
                            ->limit(1);

                        return $query->orderBy($subquery, $sortDirection);
                    }),
            ])
            ->defaultSort('created_at', 'desc')
            ->headerActions([
                Action::make('createOrganizationEvent')
                    ->label(__('Create organization event'))
                    ->icon('heroicon-o-plus')
                    ->visible(fn (): bool => $this->canCreateOrganizationEvent())
                    ->authorize(fn (): bool => $this->canCreateOrganizationEvent())
                    ->schema($this->organizationEventForm())
                    ->action(function (array $data): void {
                        $user = auth()->user();
                        abort_unless($user instanceof User, 403);

                        $categoryIds = array_values(array_map(strval(...), (array) ($data['event_category_ids'] ?? [])));
                        $startsAt = Carbon::parse((string) $data['starts_at'], 'UTC')->utc();
                        $endsAt = Carbon::parse((string) $data['ends_at'], 'UTC')->utc();
                        $price = number_format(max(0, (float) ($data['price'] ?? 0)), 2, '.', '');

                        app(OrganizationEventCreator::class)->create(
                            actorId: (string) $user->getKey(),
                            organizationId: $this->organizationId,
                            form: [
                                'title' => (string) $data['title'],
                                'description' => $data['description'] ?? null,
                                'timezone' => (string) $data['timezone'],
                                'starts_at' => $startsAt->toIso8601String(),
                                'ends_at' => $endsAt->toIso8601String(),
                                'delivery_mode' => (string) $data['delivery_mode'],
                                'visibility' => (string) $data['visibility'],
                                'registration_mode' => (string) $data['registration_mode'],
                                'pricing_mode' => (string) $data['pricing_mode'],
                                'event_category_ids' => $categoryIds,
                                'check_in_enabled' => true,
                                'participant_identity' => 'none',
                                'refunds_enabled' => false,
                                'tickets' => [[
                                    'name' => 'General admission',
                                    'code' => 'GENERAL',
                                    'description' => '',
                                    'price' => $price,
                                    'quota' => null,
                                    'max_quantity' => 1,
                                    'seating_mode' => 'none',
                                ]],
                                'seating' => [
                                    'mode' => 'general_admission',
                                    'map_name' => 'Main seating map',
                                    'sections' => [[
                                        'name' => 'Main hall',
                                        'code' => 'MAIN',
                                        'capacity' => '100',
                                        'rows' => '10',
                                        'seats_per_row' => '10',
                                        'color' => '#0f766e',
                                    ]],
                                ],
                            ],
                        );

                        Notification::make()
                            ->title(__('Event draft created.'))
                            ->success()
                            ->send();
                    }),
            ])
            ->recordActions([
                Action::make('openEvent')
                    ->label(__('Open event'))
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->url(fn (Event $record): string => EventResource::getUrl('view', ['record' => (string) $record->getKey()], panel: 'urus')),
                EditAction::make()
                    ->label(__('Quick edit'))
                    ->schema([
                        TextInput::make('title')->required()->maxLength(255),
                        Textarea::make('description')->rows(4),
                    ])
                    ->authorize(fn (Event $record): bool => $this->canManageEvent($record))
                    ->action(function (Event $record, array $data): void {
                        $user = auth()->user();
                        abort_unless($user instanceof User, 403);
                        abort_unless($this->canManageEvent($record), 403);

                        $changes = [
                            'title' => (string) $data['title'],
                            'description' => $data['description'] ?? null,
                        ];
                        $coordinator = app(EventChangeCoordinator::class);
                        $preview = $coordinator->preview($record, $changes);

                        if ($preview->blocksInPlace() || $preview->requiresReview()) {
                            Notification::make()
                                ->title(__('Change review required'))
                                ->body(trim($preview->decision->label().': '.($preview->rules[0]['reason'] ?? __('This change requires confirmation.'))))
                                ->warning()
                                ->persistent()
                                ->actions([
                                    Action::make('reviewOrganizationEventChange')
                                        ->label(__('Open event editor'))
                                        ->url(EventResource::getUrl('edit', ['record' => (string) $record->getKey()], panel: 'urus')),
                                ])
                                ->send();

                            return;
                        }

                        try {
                            $coordinator->applyContribution(
                                $record,
                                $changes,
                                $user,
                                new EventChangeConfirmation(
                                    confirmed: false,
                                    notify: true,
                                    reviewedDiff: $preview->diff,
                                ),
                            );
                        } catch (EventChangeReviewRequiredException $exception) {
                            Notification::make()
                                ->title(__('Change review required'))
                                ->body(trim($exception->assessment->decision->label().': '.($exception->assessment->rules[0]['reason'] ?? __('This change requires confirmation.'))))
                                ->warning()
                                ->persistent()
                                ->send();

                            return;
                        } catch (\Throwable $exception) {
                            Notification::make()
                                ->title(__('Could not update event'))
                                ->body($exception->getMessage())
                                ->warning()
                                ->persistent()
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->title(__('Event updated'))
                            ->success()
                            ->send();
                    }),
            ]);
    }

    /**
     * @return array<int, \Filament\Schemas\Components\Component>
     */
    private function organizationEventForm(): array
    {
        $timezone = (string) config('app.default_user_timezone', 'Asia/Kuala_Lumpur');
        $startsAt = now($timezone)->addDays(7)->setTime(20, 0);
        $pickerTimezone = static function (Get $get) use ($timezone): string {
            $selected = $get('timezone');

            return is_string($selected) && in_array($selected, \DateTimeZone::listIdentifiers(), true)
                ? $selected
                : $timezone;
        };

        return [
            TextInput::make('title')->required()->maxLength(255),
            Textarea::make('description')->rows(4),
            DateTimePicker::make('starts_at')
                ->required()
                ->timezone($pickerTimezone)
                ->default($startsAt),
            DateTimePicker::make('ends_at')
                ->required()
                ->timezone($pickerTimezone)
                ->after('starts_at')
                ->default($startsAt->copy()->addHours(2)),
            TextInput::make('timezone')
                ->required()
                ->live()
                ->rule('timezone')
                ->default($timezone)
                ->maxLength(64),
            Select::make('delivery_mode')
                ->label(__('Format'))
                ->options(EventFormat::options())
                ->default(EventFormat::InPerson->value)
                ->required(),
            Select::make('visibility')
                ->options(EventVisibility::options())
                ->default(EventVisibility::Public->value)
                ->required(),
            Select::make('registration_mode')
                ->options(RegistrationMode::options())
                ->default(RegistrationMode::Required->value)
                ->required(),
            Select::make('pricing_mode')
                ->options(collect(PricingMode::cases())
                    ->reject(fn (PricingMode $mode): bool => $mode === PricingMode::Mixed)
                    ->mapWithKeys(fn (PricingMode $mode): array => [$mode->value => $mode->label()])
                    ->all())
                ->default(PricingMode::Free->value)
                ->required(),
            TextInput::make('price')
                ->label(__('Ticket price'))
                ->numeric()
                ->minValue(0)
                ->default(0),
            Select::make('event_category_ids')
                ->label(__('Categories'))
                ->multiple()
                ->required()
                ->options(fn (): array => app(EventCategoryCatalog::class)->options()),
        ];
    }

    private function canCreateOrganizationEvent(): bool
    {
        if ($this->canCreateOrganizationEventCache !== null) {
            return $this->canCreateOrganizationEventCache;
        }

        $user = auth()->user();

        return $this->canCreateOrganizationEventCache = $user instanceof User
            && $this->organizationId !== ''
            && app(OrganizationAccess::class)->canCreateEvent((string) $user->getKey(), $this->organizationId);
    }

    private function canManageEvent(Event $event): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && $event->owner_type === (new Organization)->getMorphClass()
            && (string) $event->owner_id === $this->organizationId
            && $event->userHasScopedEventPermission($user, 'event.update');
    }

    /**
     * @return Builder<Event>
     */
    private function eventsQuery(): Builder
    {
        $organizationMorphType = (new Organization)->getMorphClass();

        return Event::query()
            ->withoutOwnerScope()
            ->where('owner_type', $organizationMorphType)
            ->where('owner_id', $this->organizationId)
            ->with(['occurrences'])
            ->withCount('occurrences');
    }
}
