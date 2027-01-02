<?php

declare(strict_types=1);

namespace App\Features\Events\EntryPoints\Filament\Resources\Events\Pages;

use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Events\Api\AdminEventWriter;
use App\Features\Events\Api\Data\EventChangeConfirmation;
use App\Features\Events\Api\Enums\EventChangeDecision;
use App\Features\Events\Api\EventAuthoring;
use App\Features\Events\EntryPoints\Filament\Resources\Events\EventResource;
use App\Features\Events\EntryPoints\Filament\Support\EventChangeActions;
use App\Features\Events\Exceptions\EventChangeReviewRequiredException;
use App\Features\Events\Models\Event;
use App\Features\Events\Support\UrusEventVisibility;
use App\Models\User;
use App\Shared\Contributions\Support\RedirectsDirectoryEditsForReview;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;
use LogicException;

final class EditEvent extends EditRecord
{
    use RedirectsDirectoryEditsForReview;

    #[\Override]
    protected static string $resource = EventResource::class;

    /** @var array<string, mixed>|null */
    #[Locked]
    public ?array $pendingChangeReview = null;

    /** @var array<string, array{before: mixed, after: mixed}>|null */
    #[Locked]
    public ?array $pendingChangeDiff = null;

    #[\Override]
    public function mount(int|string $record): void
    {
        if (! $this->redirectDirectoryEditForReview($record)) {
            parent::mount($record);
        }
    }

    #[\Override]
    public function unmountAction(bool|string|null $cancelParentActions = null): void
    {
        parent::unmountAction($cancelParentActions);

        $this->pendingChangeReview = null;
        $this->pendingChangeDiff = null;
    }

    #[\Override]
    protected function authorizeAccess(): void
    {
        $this->requireDirectoryPublishingPermission();

        parent::authorizeAccess();
    }

    protected function contributionSubjectRouteSegment(): string
    {
        return ContributionSubjectType::Event->publicRouteSegment();
    }

    #[\Override]
    public function save(bool $shouldRedirect = true, bool $shouldSendSavedNotification = true): void
    {
        try {
            parent::save($shouldRedirect, $shouldSendSavedNotification);
        } catch (EventChangeReviewRequiredException $exception) {
            $assessment = $exception->assessment;

            if ($assessment->decision === EventChangeDecision::ReplacementRequired
                || $assessment->decision === EventChangeDecision::Blocked) {
                Notification::make()
                    ->title(__('Change review required'))
                    ->body(__('This change cannot be saved in place. Use the Changes actions to create or link a replacement, or correct the blocked fields.'))
                    ->warning()
                    ->persistent()
                    ->send();

                return;
            }

            $this->pendingChangeReview = $assessment->toArray();
            $this->pendingChangeDiff = $assessment->diff;
            $this->mountAction('confirmEventChange');
        }
    }

    #[\Override]
    protected function getHeaderActions(): array
    {
        $deleteAction = DeleteAction::make();

        if (UrusEventVisibility::isDirectEventWorkspace()) {
            $deleteAction->successRedirectUrl(static fn (): string => route('home'));
        }

        return [
            Action::make('confirmEventChange')
                ->label(__('Review and save'))
                ->modalHeading(__('Review event change'))
                ->modalDescription(fn (): string => $this->reviewAssessmentDescription())
                ->visible(fn (): bool => $this->pendingChangeReview !== null)
                ->schema([
                    Textarea::make('public_message')
                        ->label(__('Public notice'))
                        ->rows(3)
                        ->maxLength(2000),
                    Textarea::make('internal_note')
                        ->label(__('Internal note'))
                        ->rows(2),
                ])
                ->action(function (array $data): void {
                    $this->saveReviewedEventChange($data);
                }),
            EventChangeActions::group(),
            $deleteAction,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function saveReviewedEventChange(array $data): void
    {
        $record = $this->getRecord();

        if (! $record instanceof Event) {
            return;
        }

        try {
            $eventId = app(AdminEventWriter::class)->save(
                data: $this->form->getState(),
                actorId: (string) $this->authenticatedUser()->getKey(),
                eventId: (string) $record->getKey(),
                changeConfirmation: new EventChangeConfirmation(
                    confirmed: true,
                    notify: true,
                    publicMessage: filled($data['public_message'] ?? null) ? (string) $data['public_message'] : null,
                    internalNote: filled($data['internal_note'] ?? null) ? (string) $data['internal_note'] : null,
                    resolution: 'same_event',
                    reviewedDiff: $this->pendingChangeDiff,
                ),
            );
        } catch (EventChangeReviewRequiredException $exception) {
            $this->pendingChangeReview = $exception->assessment->toArray();
            $this->pendingChangeDiff = $exception->assessment->diff;

            Notification::make()
                ->title(__('Change review required'))
                ->body($this->assessmentSummary($exception->assessment->toArray()))
                ->warning()
                ->persistent()
                ->send();

            return;
        }

        Notification::make()
            ->title(__('Event updated'))
            ->success()
            ->send();

        $this->redirect(EventResource::getUrl('view', ['record' => $eventId]));
    }

    private function reviewAssessmentDescription(): string
    {
        $summary = $this->assessmentSummary($this->pendingChangeReview);

        return trim($summary.' '.__('Confirm the reviewed change. Attendees and tracked users will receive the public notice.'));
    }

    /**
     * @param  array<string, mixed>|null  $assessment
     */
    private function assessmentSummary(?array $assessment): string
    {
        if (! is_array($assessment)) {
            return '';
        }

        $decision = (string) ($assessment['decision_label'] ?? '');
        $rules = [];

        foreach (is_array($assessment['rules'] ?? null) ? $assessment['rules'] : [] as $rule) {
            if (is_array($rule) && is_string($rule['reason'] ?? null) && $rule['reason'] !== '') {
                $rules[] = $rule['reason'];
            }
        }

        $rules = array_values(array_unique($rules));
        $fields = [];

        foreach (is_array($assessment['changed_fields'] ?? null) ? $assessment['changed_fields'] : [] as $field) {
            if (is_string($field) && $field !== '') {
                $fields[] = str($field)->headline()->toString();
            }
        }

        $changedFields = $fields !== []
            ? (string) __('Changed fields: :fields.', ['fields' => implode(', ', $fields)])
            : null;

        $parts = array_values(array_filter([
            $decision !== '' ? $decision.':' : null,
            $rules !== [] ? implode(' ', $rules) : null,
            $changedFields,
        ]));

        return implode(' ', $parts);
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $event = $this->getRecord();

        if (! $event instanceof Event) {
            throw new LogicException('The Event resource can only edit event records.');
        }

        return array_replace(
            $data,
            app(EventAuthoring::class)->adminFormState((string) $event->getKey()),
        );
    }

    protected function handleRecordUpdate(Model $record, array $data): Event
    {
        if (! $record instanceof Event) {
            throw new LogicException('The Event resource can only update event records.');
        }

        return Event::query()->with(['accessPolicy', 'references', 'series', 'classifications', 'keyPeople', 'languages', 'media', 'institution', 'venue', 'primaryLocation.venueSpace'])->findOrFail(
            app(AdminEventWriter::class)->save($data, (string) $this->authenticatedUser()->getKey(), (string) $record->getKey()),
        );
    }

    private function authenticatedUser(): User
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            throw new AuthorizationException('An authenticated admin is required to save an event.');
        }

        return $user;
    }
}
