<?php

namespace App\Features\Events\EntryPoints\Filament\Widgets;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\UrlSanitizer;
use AIArmada\CommerceSupport\Support\UserDateTimeFormatter;
use App\Features\Events\EntryPoints\Filament\Resources\Events\EventResource;
use App\Features\Events\EntryPoints\Ui\SubmitterContactPresenter;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Features\Institutions\Api\InstitutionLookup;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Api\MembershipDirectory;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Persons\Api\PersonLookup;
use App\Features\Persons\Models\Person;
use App\Shared\Auth\AccountActor;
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

    public function boot(): void
    {
        OwnerContext::setForRequest(null);
    }

    #[\Override]
    protected static ?int $sort = 1;

    #[\Override]
    protected int|string|array $columnSpan = 'full';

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
            ->poll('30s')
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
                    ->url(fn (Event $record): string => EventResource::getUrl('edit', ['record' => $record], panel: 'ahli'))
                    ->visible(fn (Event $record): bool => auth()->user()?->can('approve', $record) ?? false),
            ])
            ->emptyStateHeading('No events need approval right now')
            ->emptyStateDescription('Pending public submissions for your institutions and persons will appear here.');
    }

    /**
     * @return Builder<Event>
     */
    private function getPendingApprovalEventsQuery(): Builder
    {
        $user = auth()->user();

        /** @var Builder<Event> $query */
        $query = Event::query()
            ->with([
                'primaryOrganizerInvolvement.involveable',
                'institution',
                'submissions.submitter',
            ])
            ->where('status', 'pending')
            ->whereHas('submissions');

        if (! $user instanceof AccountActor) {
            return $query->whereRaw('1 = 0');
        }

        $memberships = app(MembershipDirectory::class);
        $institutionIds = $memberships->subjectIdsFor($user->actorId(), MemberSubjectType::Institution);
        $personIds = $memberships->subjectIdsFor($user->actorId(), MemberSubjectType::Person);

        $institutionMorphType = app(InstitutionLookup::class)->institutionMorphType();
        $personMorphType = app(PersonLookup::class)->personMorphType();

        return $query->where(function (Builder $eventQuery) use ($institutionIds, $personIds, $institutionMorphType, $personMorphType): void {
            $eventQuery->orWhere(function (Builder $involvementOrganizerQuery) use ($institutionIds, $personIds, $institutionMorphType, $personMorphType): void {
                $involvementOrganizerQuery->whereHas('involvements', function (Builder $involvementQuery) use ($institutionIds, $personIds, $institutionMorphType, $personMorphType): void {
                    $involvementQuery
                        ->where('role_code', 'organizer')
                        ->where('is_primary', true)
                        ->where(function (Builder $q) use ($institutionIds, $personIds, $institutionMorphType, $personMorphType): void {
                            $q->where(function (Builder $instQuery) use ($institutionIds, $institutionMorphType): void {
                                $instQuery->where('involveable_type', $institutionMorphType)
                                    ->whereIn('involveable_id', $institutionIds);
                            })->orWhere(function (Builder $spkQuery) use ($personIds, $personMorphType): void {
                                $spkQuery->where('involveable_type', $personMorphType)
                                    ->whereIn('involveable_id', $personIds);
                            });
                        });
                });
            });

            $eventQuery->orWhere(function (Builder $institutionLinkedQuery) use ($institutionIds): void {
                // Event location institution is stored on the events table.
                $institutionLinkedQuery->whereIn('institution_id', $institutionIds);
            });
        });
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
        $submission = $this->latestSubmission($record);

        if (! $submission instanceof EventSubmission || ! $submission->created_at) {
            return '-';
        }

        $createdAt = Carbon::instance($submission->created_at);
        $date = UserDateTimeFormatter::translatedFormat($createdAt, 'd M Y');
        $time = UserDateTimeFormatter::format($createdAt, 'h:i A');

        return trim($date.', '.$time, ', ');
    }

    private function latestSubmission(Event $record): ?EventSubmission
    {
        /** @var EventSubmission|null $submission */
        $submission = $record->submissions
            ->sortByDesc(fn (EventSubmission $submission): int => $submission->created_at?->getTimestamp() ?? 0)
            ->first();

        return $submission;
    }
}
