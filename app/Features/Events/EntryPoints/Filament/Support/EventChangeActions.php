<?php

declare(strict_types=1);

namespace App\Features\Events\EntryPoints\Filament\Support;

use App\Features\Events\Actions\Changes\CreateReplacementDraftAction;
use App\Features\Events\Actions\Changes\FinalizeEventReplacementAction;
use App\Features\Events\Api\Enums\EventChangeType;
use App\Features\Events\Api\EventChangePublisher;
use App\Features\Events\EntryPoints\Filament\Resources\Events\EventResource;
use App\Features\Events\Models\Event;
use App\Features\Events\Support\UrusEventVisibility;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

final class EventChangeActions
{
    public static function group(): ActionGroup
    {
        return ActionGroup::make([
            self::createReplacementAction(),
            self::linkReplacementAction(),
            self::postponeAction(),
        ])
            ->label(__('Changes'))
            ->icon(Heroicon::OutlinedArrowPathRoundedSquare)
            ->color('info')
            ->visible(fn (mixed $record = null): bool => ! $record instanceof Event
                || (self::user() instanceof User && Gate::forUser(self::user())->allows('publishChange', $record)));
    }

    public static function createReplacementAction(): Action
    {
        return Action::make('createReplacement')
            ->label(__('Create replacement draft'))
            ->icon(Heroicon::OutlinedDocumentDuplicate)
            ->color('warning')
            ->requiresConfirmation()
            ->modalHeading(__('Create replacement draft'))
            ->modalDescription(__('The original event will remain untouched and a new draft replacement will be created.'))
            ->visible(fn (Event $record): bool => self::replacementWorkflowAvailable())
            ->authorize(fn (Event $record): bool => self::replacementWorkflowAvailable()
                && self::user() instanceof User
                && Gate::forUser(self::user())->allows('createReplacement', $record))
            ->action(function (Event $record): void {
                $user = self::requireUser();
                $replacement = app(CreateReplacementDraftAction::class)->handle($record, $user);

                Notification::make()
                    ->title(__('Replacement draft created'))
                    ->body(__('The original event was not changed. Continue preparing the replacement draft.'))
                    ->success()
                    ->send();

                redirect(EventResource::getUrl('edit', [
                    'record' => $replacement->getKey(),
                ], panel: Filament::getCurrentPanel()?->getId() ?? 'admin'));
            });
    }

    public static function linkReplacementAction(): Action
    {
        return Action::make('linkReplacement')
            ->label(__('Link existing replacement'))
            ->icon(Heroicon::OutlinedLink)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('Link a replacement and finalize the original'))
            ->modalDescription(__('The original record keeps its details and becomes cancelled or postponed. Existing commitments are never transferred automatically.'))
            ->schema([
                Select::make('replacement_event_id')
                    ->label(__('Replacement event'))
                    ->searchable()
                    ->required()
                    ->options(static fn (Event $record): array => self::eligibleReplacementOptions($record)),
                Select::make('disposition')
                    ->label(__('Original event outcome'))
                    ->options([
                        'cancelled' => __('Cancelled'),
                        'postponed' => __('Postponed'),
                    ])
                    ->default('cancelled')
                    ->required(),
                Textarea::make('public_message')
                    ->label(__('Public notice'))
                    ->rows(3)
                    ->maxLength(2000),
                Textarea::make('internal_note')
                    ->label(__('Internal note'))
                    ->rows(2),
            ])
            ->visible(fn (Event $record): bool => self::replacementWorkflowAvailable() && ! $record->hasFinalizedReplacement())
            ->authorize(fn (Event $record): bool => self::replacementWorkflowAvailable()
                && self::user() instanceof User
                && Gate::forUser(self::user())->allows('linkReplacement', $record))
            ->action(function (Event $record, array $data): void {
                $user = self::requireUser();
                $replacement = Event::query()->withoutOwnerScope()->findOrFail((string) $data['replacement_event_id']);

                app(FinalizeEventReplacementAction::class)->handle(
                    source: $record,
                    replacement: $replacement,
                    actor: $user,
                    disposition: (string) $data['disposition'],
                    publicMessage: filled($data['public_message'] ?? null) ? (string) $data['public_message'] : null,
                    internalNote: filled($data['internal_note'] ?? null) ? (string) $data['internal_note'] : null,
                );

                Notification::make()
                    ->title(__('Replacement linked'))
                    ->body(__('The original event now points to the replacement and affected users were notified.'))
                    ->success()
                    ->send();

                redirect(EventResource::getUrl('view', [
                    'record' => $record->getKey(),
                ], panel: Filament::getCurrentPanel()?->getId() ?? 'admin'));
            });
    }

    public static function postponeAction(): Action
    {
        return Action::make('postpone')
            ->label(__('Postpone event'))
            ->icon(Heroicon::OutlinedClock)
            ->color('warning')
            ->requiresConfirmation()
            ->modalHeading(__('Postpone event'))
            ->modalDescription(__('The original event remains visible as postponed with no confirmed time. Registrations can be handled later.'))
            ->schema([
                Textarea::make('public_message')
                    ->label(__('Public notice'))
                    ->rows(3)
                    ->maxLength(2000),
                Textarea::make('internal_note')
                    ->label(__('Internal note'))
                    ->rows(2),
            ])
            ->authorize(fn (Event $record): bool => self::user() instanceof User
                && Gate::forUser(self::user())->allows('publishChange', $record))
            ->action(function (Event $record, array $data): void {
                $user = self::requireUser();

                app(EventChangePublisher::class)->publish(
                    eventId: (string) $record->getKey(),
                    actorId: (string) $user->getKey(),
                    type: EventChangeType::Postponed,
                    publicMessage: filled($data['public_message'] ?? null) ? (string) $data['public_message'] : null,
                    internalNote: filled($data['internal_note'] ?? null) ? (string) $data['internal_note'] : null,
                    notify: true,
                );

                Notification::make()
                    ->title(__('Event postponed'))
                    ->body(__('Committed users will be notified with the postponement notice.'))
                    ->success()
                    ->send();
            });
    }

    /**
     * @return array<string, string>
     */
    private static function eligibleReplacementOptions(Event $source): array
    {
        return Event::query()
            ->where('status', 'approved')
            ->where('visibility', 'public')
            ->whereKeyNot($source->getKey())
            ->where('owner_type', $source->owner_type)
            ->where('owner_id', $source->owner_id)
            ->where('published_at', '<=', now())
            ->whereHas('occurrences', function ($query): void {
                $table = $query->getModel()->getTable();
                $query
                    ->whereIn("{$table}.status", ['scheduled', 'published', 'rescheduled', 'delayed', 'live'])
                    ->where("{$table}.visibility", 'public')
                    ->whereNotNull("{$table}.starts_at")
                    ->where("{$table}.starts_at", '>=', now());
            })
            ->orderBy('title')
            ->limit(100)
            ->pluck('title', 'id')
            ->mapWithKeys(static fn (mixed $title, mixed $id): array => [(string) $id => is_string($title) && $title !== '' ? $title : (string) $id])
            ->all();
    }

    private static function user(): mixed
    {
        return auth()->user();
    }

    private static function replacementWorkflowAvailable(): bool
    {
        return ! UrusEventVisibility::isDirectEventWorkspace();
    }

    private static function requireUser(): User
    {
        $user = self::user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
}
