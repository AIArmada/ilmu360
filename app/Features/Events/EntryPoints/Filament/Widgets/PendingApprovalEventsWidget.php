<?php

namespace App\Features\Events\EntryPoints\Filament\Widgets;

use AIArmada\CommerceSupport\Support\UrlSanitizer;
use AIArmada\CommerceSupport\Support\UserDateTimeFormatter;
use App\Features\Events\EntryPoints\Filament\Resources\Events\EventResource;
use App\Features\Events\EntryPoints\Ui\SubmitterContactPresenter;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Features\Events\Support\UrusEventVisibility;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Models\User;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

class PendingApprovalEventsWidget extends TableWidget
{
    #[\Override]
    protected static bool $isLazy = false;

    #[\Override]
    protected static ?int $sort = 1;

    #[\Override]
    protected int|string|array $columnSpan = 'full';

    #[\Override]
    public static function canView(): bool
    {
        $user = auth()->user();

        return $user instanceof User && UrusEventVisibility::hasAnyScopedApprovePermission($user);
    }

    #[\Override]
    protected function getTableHeading(): ?string
    {
        return 'Events Needing Approval';
    }

    #[\Override]
    public function table(Table $table): Table
    {
        return $table
            ->query($this->getPendingApprovalEventsQuery())
            ->poll('120s')
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('title')
                    ->label('Event')
                    ->searchable()
                    ->sortable()
                    ->wrap(),
                TextColumn::make('approval_scope')
                    ->label('Institution / Person')
                    ->getStateUsing(fn (Event $record): string => $this->getApprovalScopeLabel($record))
                    ->wrap(),
                TextColumn::make('submission_submitter')
                    ->label('Submitter')
                    ->getStateUsing(fn (Event $record): string => SubmitterContactPresenter::labelForEvent($record))
                    ->url(fn (Event $record): ?string => UrlSanitizer::sanitize(SubmitterContactPresenter::whatsappUrlForEvent($record)))
                    ->openUrlInNewTab()
                    ->wrap(),
                TextColumn::make('submission_recorded_at')
                    ->label('Submitted')
                    ->getStateUsing(fn (Event $record): string => $this->getSubmissionRecordedAtLabel($record))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('created_at', match ($direction) {
                        'asc' => 'asc',
                        'desc' => 'desc',
                        default => throw new \InvalidArgumentException('Invalid sort direction.'),
                    })),
            ])
            ->recordActions([
                Action::make('review')
                    ->label('Review')
                    ->icon('heroicon-o-pencil-square')
                    ->url(fn (Event $record): string => EventResource::getUrl('view', ['record' => $record], panel: 'urus'))
                    ->visible(fn (Event $record): bool => auth()->user()?->can('approve', $record) ?? false),
            ])
            ->emptyStateHeading('No events need approval right now')
            ->emptyStateDescription('Pending public submissions for your selected workspace will appear here.');
    }

    /**
     * @return Builder<Event>
     */
    private function getPendingApprovalEventsQuery(): Builder
    {
        $user = auth()->user();

        if (! $user instanceof User || ! UrusEventVisibility::hasAnyScopedApprovePermission($user)) {
            return Event::query()->whereRaw('1 = 0');
        }

        if (! UrusEventVisibility::isUrusPanel()) {
            $authorizedIds = $this->basePendingApprovalQuery()
                ->get()
                ->filter(static fn (Event $event): bool => $event->userCanApprovePublicSubmission($user))
                ->modelKeys();

            $query = $this->basePendingApprovalQuery();

            return $authorizedIds === []
                ? $query->whereRaw('1 = 0')
                : $query->whereIn($query->getModel()->getQualifiedKeyName(), $authorizedIds);
        }

        return $this->basePendingApprovalQuery()
            ->whereDoesntHave('submissions', static function (Builder $submissions) use ($user): void {
                $submissions
                    ->where('submitter_type', $user->getMorphClass())
                    ->where('submitter_id', (string) $user->getKey());
            });
    }

    /**
     * @return Builder<Event>
     */
    private function basePendingApprovalQuery(): Builder
    {
        /** @var Builder<Event> $query */
        $query = Event::query()
            ->with([
                'primaryOrganizerInvolvement.involveable',
                'institution',
                'persons',
                'submissions:id,event_id,submitter_type,submitter_id',
                'latestSubmission.submitter',
                'latestSubmission.contactMethods',
            ])
            ->where('status', 'pending')
            ->whereHas('submissions');

        return $query;
    }

    private function getApprovalScopeLabel(Event $record): string
    {
        if ($record->organizer instanceof Institution) {
            return 'Institution: '.$record->organizer->name;
        }

        if ($record->organizer instanceof Person) {
            return 'Person: '.$record->organizer->formatted_name;
        }

        if ($record->institution instanceof Institution) {
            return 'Institution: '.$record->institution->name;
        }

        return '-';
    }

    private function getSubmissionRecordedAtLabel(Event $record): string
    {
        $submission = $record->latestSubmission;

        if (! $submission instanceof EventSubmission || ! $submission->created_at) {
            return '-';
        }

        $createdAt = Carbon::instance($submission->created_at);
        $date = UserDateTimeFormatter::translatedFormat($createdAt, 'd M Y');
        $time = UserDateTimeFormatter::format($createdAt, 'h:i A');

        return trim($date.', '.$time, ', ');
    }
}
