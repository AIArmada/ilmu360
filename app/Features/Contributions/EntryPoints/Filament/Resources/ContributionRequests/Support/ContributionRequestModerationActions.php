<?php

declare(strict_types=1);

namespace App\Features\Contributions\EntryPoints\Filament\Resources\ContributionRequests\Support;

use App\Features\Contributions\Api\ContributionRequestLifecycle;
use App\Features\Contributions\EntryPoints\Filament\Resources\ContributionRequests\ContributionRequestResource;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Enums\ContributionRequestType;
use App\Features\Contributions\Exceptions\ContributionRequestAlreadyReviewedException;
use App\Features\Contributions\Exceptions\ContributionRequestNotPendingException;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Events\Api\Data\EventChangeAssessment;
use App\Features\Events\Api\Data\EventChangeConfirmation;
use App\Features\Events\Exceptions\EventChangeReviewRequiredException;
use App\Features\Events\Models\Event;
use App\Features\Events\Services\EventChangeCoordinator;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use RuntimeException;

final class ContributionRequestModerationActions
{
    public static function approveAction(bool $redirectToView = false): Action
    {
        return Action::make('approve')
            ->label('Approve')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading('Approve Contribution Request')
            ->modalDescription('Approve this request and apply the proposed change.')
            ->schema(function (ContributionRequest $record): array {
                $fields = [
                    Textarea::make('reviewer_note')
                        ->label('Reviewer Note')
                        ->rows(3)
                        ->maxLength(2000),
                ];

                $assessment = self::eventChangeAssessment($record);

                if ($assessment instanceof EventChangeAssessment && ($assessment->requiresReview() || $assessment->blocksInPlace())) {
                    $fields[] = Textarea::make('reviewed_change_preview')
                        ->label('Reviewed Change')
                        ->default(self::describeAssessment($assessment))
                        ->disabled()
                        ->dehydrated(false)
                        ->rows(8);
                    $fields[] = Hidden::make('reviewed_diff_hash')
                        ->default(self::diffHash($assessment->diff));

                    if (! $assessment->blocksInPlace()) {
                        $fields[] = Toggle::make('confirm_change')
                            ->label('I reviewed the change above and confirm approval')
                            ->default(false);
                        $fields[] = Select::make('change_resolution')
                            ->label('Change Resolution')
                            ->options([
                                'same_event' => 'Apply to this event',
                                'different_event' => 'Requires a different event',
                            ])
                            ->default('same_event')
                            ->required();
                        $fields[] = Textarea::make('public_message')
                            ->label('Public Message')
                            ->rows(2)
                            ->maxLength(2000);
                        $fields[] = Textarea::make('internal_note')
                            ->label('Internal Note')
                            ->rows(2)
                            ->maxLength(2000);
                    }
                }

                return $fields;
            })
            ->authorize(fn (ContributionRequest $record): bool => auth()->user()?->can('review', $record) ?? false)
            ->visible(fn (ContributionRequest $record): bool => $record->status === ContributionRequestStatus::Pending
                && (auth()->user()?->can('review', $record) ?? false))
            ->action(function (ContributionRequest $record, array $data, ContributionRequestLifecycle $contributionRequestLifecycle, Component $livewire) use ($redirectToView): void {
                $user = auth()->user();

                abort_unless($user instanceof User, 403);

                $assessment = self::eventChangeAssessment($record);

                if ($assessment instanceof EventChangeAssessment && $assessment->blocksInPlace()) {
                    self::notifyDanger(__('This change cannot be approved in place. Use the event change workflow or reject the request instead.'));

                    return;
                }

                $confirmation = null;

                if ($assessment instanceof EventChangeAssessment && $assessment->requiresReview()) {
                    if (! (bool) ($data['confirm_change'] ?? false)
                        || ! hash_equals(self::diffHash($assessment->diff), (string) ($data['reviewed_diff_hash'] ?? ''))) {
                        self::notifyDanger(__('Confirm the reviewed event change before approving this request.'));

                        return;
                    }

                    if ((string) ($data['change_resolution'] ?? 'same_event') !== 'same_event') {
                        self::notifyDanger(__('This event change requires a different event or a separate replacement workflow.'));

                        return;
                    }

                    $confirmation = new EventChangeConfirmation(
                        confirmed: true,
                        publicMessage: filled($data['public_message'] ?? null) ? (string) $data['public_message'] : null,
                        internalNote: filled($data['internal_note'] ?? null) ? (string) $data['internal_note'] : null,
                        resolution: 'same_event',
                        reviewedDiff: $assessment->diff,
                    );
                }

                try {
                    $contributionRequestLifecycle->approve(
                        (string) $record->getKey(),
                        (string) $user->getKey(),
                        filled($data['reviewer_note'] ?? null) ? (string) $data['reviewer_note'] : null,
                        $confirmation,
                    );
                } catch (ContributionRequestAlreadyReviewedException $exception) {
                    self::notifyDanger($exception->getMessage());

                    if ($redirectToView) {
                        self::redirectToView($livewire, $record);
                    }

                    return;
                } catch (ContributionRequestNotPendingException) {
                    self::notifyDanger(__('This request is no longer pending review. Please refresh to see its current status.'));

                    if ($redirectToView) {
                        self::redirectToView($livewire, $record);
                    }

                    return;
                } catch (EventChangeReviewRequiredException $exception) {
                    self::notifyDanger($exception->getMessage());

                    return;
                } catch (ValidationException $exception) {
                    self::notifyDanger(self::firstValidationMessage($exception, __('Could not approve this request.')));

                    return;
                } catch (LockTimeoutException) {
                    self::notifyDanger(__('The review service is busy. Please try again in a moment.'));

                    if ($redirectToView) {
                        self::redirectToView($livewire, $record);
                    }

                    return;
                } catch (AuthorizationException $exception) {
                    self::notifyDanger(self::authorizationMessage($exception));

                    return;
                } catch (RuntimeException $exception) {
                    self::notifyDanger($exception->getMessage() !== ''
                        ? $exception->getMessage()
                        : __('Could not approve this request.'));

                    return;
                }

                ContributionRequestResource::flushNavigationBadgeCache();

                Notification::make()
                    ->title('Contribution request approved')
                    ->success()
                    ->send();

                if ($redirectToView) {
                    self::redirectToView($livewire, $record);
                }
            });
    }

    public static function rejectAction(bool $redirectToView = false): Action
    {
        return Action::make('reject')
            ->label('Reject')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->modalHeading('Reject Contribution Request')
            ->modalDescription('Reject this request and record the moderation reason.')
            ->schema([
                Select::make('reason_code')
                    ->label('Reason')
                    ->options(ContributionRequestPresenter::rejectionReasonOptions())
                    ->required(),
                Textarea::make('reviewer_note')
                    ->label('Reviewer Note')
                    ->rows(3)
                    ->maxLength(2000),
            ])
            ->authorize(fn (ContributionRequest $record): bool => auth()->user()?->can('review', $record) ?? false)
            ->visible(fn (ContributionRequest $record): bool => $record->status === ContributionRequestStatus::Pending
                && (auth()->user()?->can('review', $record) ?? false))
            ->action(function (ContributionRequest $record, array $data, ContributionRequestLifecycle $contributionRequestLifecycle, Component $livewire) use ($redirectToView): void {
                $user = auth()->user();

                abort_unless($user instanceof User, 403);

                try {
                    $contributionRequestLifecycle->reject(
                        (string) $record->getKey(),
                        (string) $user->getKey(),
                        (string) $data['reason_code'],
                        filled($data['reviewer_note'] ?? null) ? (string) $data['reviewer_note'] : null,
                    );
                } catch (ContributionRequestAlreadyReviewedException $exception) {
                    self::notifyDanger($exception->getMessage());

                    if ($redirectToView) {
                        self::redirectToView($livewire, $record);
                    }

                    return;
                } catch (ContributionRequestNotPendingException) {
                    self::notifyDanger(__('This request is no longer pending review. Please refresh to see its current status.'));

                    if ($redirectToView) {
                        self::redirectToView($livewire, $record);
                    }

                    return;
                } catch (ValidationException $exception) {
                    self::notifyDanger(self::firstValidationMessage($exception, __('Could not review this request.')));

                    return;
                } catch (LockTimeoutException) {
                    self::notifyDanger(__('The review service is busy. Please try again in a moment.'));

                    if ($redirectToView) {
                        self::redirectToView($livewire, $record);
                    }

                    return;
                } catch (AuthorizationException $exception) {
                    self::notifyDanger(self::authorizationMessage($exception));

                    return;
                } catch (RuntimeException $exception) {
                    self::notifyDanger($exception->getMessage() !== ''
                        ? $exception->getMessage()
                        : __('Could not review this request.'));

                    return;
                }

                ContributionRequestResource::flushNavigationBadgeCache();

                Notification::make()
                    ->title('Contribution request rejected')
                    ->danger()
                    ->send();

                if ($redirectToView) {
                    self::redirectToView($livewire, $record);
                }
            });
    }

    private static function eventChangeAssessment(ContributionRequest $record): ?EventChangeAssessment
    {
        if ($record->type !== ContributionRequestType::Update) {
            return null;
        }

        $entity = $record->entity;

        if (! $entity instanceof Event) {
            return null;
        }

        $payload = $record->proposed_data;

        if (! is_array($payload)) {
            return null;
        }

        return app(EventChangeCoordinator::class)->preview($entity, $payload);
    }

    private static function describeAssessment(EventChangeAssessment $assessment): string
    {
        $lines = [$assessment->decision->label()];

        foreach ($assessment->rules as $rule) {
            $lines[] = '- '.$rule['reason'];
        }

        $lines[] = (string) json_encode(
            $assessment->diff,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, array{before: mixed, after: mixed}>  $diff
     */
    private static function diffHash(array $diff): string
    {
        return hash('sha256', (string) json_encode($diff, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private static function notifyDanger(string $title): void
    {
        Notification::make()
            ->title($title !== '' ? $title : __('Could not review this request.'))
            ->danger()
            ->send();
    }

    private static function firstValidationMessage(ValidationException $exception, string $fallback): string
    {
        $message = collect($exception->errors())->flatten()->first();

        return is_string($message) && $message !== '' ? $message : $fallback;
    }

    private static function authorizationMessage(AuthorizationException $exception): string
    {
        return $exception->getMessage() !== ''
            ? $exception->getMessage()
            : __('You are not authorized to review this contribution request.');
    }

    private static function redirectToView(Component $livewire, ContributionRequest $record): void
    {
        $livewire->redirect(
            ContributionRequestResource::isUrusPanel()
                ? ContributionRequestResource::getUrl('index')
                : ContributionRequestResource::getUrl('view', ['record' => $record]),
            navigate: true,
        );
    }
}
