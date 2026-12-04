<?php

namespace App\Features\Events\Notifications;

use AIArmada\Events\Features\Governance\Models\EventSubmission;
use App\Features\Communications\Api\InAppNotificationPayload;
use App\Features\Communications\Api\NotificationCadence;
use App\Features\Communications\Api\NotificationCatalog;
use App\Features\Communications\Api\NotificationDispatch;
use App\Features\Communications\Api\NotificationDispatchData;
use App\Features\Communications\Api\NotificationMessageRendering;
use App\Features\Communications\Api\NotificationPriority;
use App\Features\Communications\Api\NotificationTrigger;
use App\Features\Discovery\Api\EventSearchReader;
use App\Features\Engagement\Api\EngagementSubjectType;
use App\Features\Engagement\Api\SubjectFollows;
use App\Features\Events\Api\Enums\EventChangeType;
use App\Features\Events\Api\Enums\EventVisibility;
use App\Features\Events\Api\EventChangeSeverity;
use App\Features\Events\Api\EventRegistrationNotifications;
use App\Features\Events\Contracts\EventReminderNotificationDispatch;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventChangeAnnouncement;
use App\Features\Events\Models\Series;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Api\MemberPermissions;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use App\Features\Registration\Api\RegistrationConfirmationFactsReader;
use App\Features\Registration\Api\RegistrationNotificationAudience;
use App\Features\SavedSearches\Api\SavedSearchReader;
use App\Features\SavedSearches\Api\SavedSearchSnapshot;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class EventNotificationService implements EventRegistrationNotifications, EventReminderNotificationDispatch
{
    public function __construct(
        protected NotificationDispatch $notificationDispatch,
        protected EventSearchReader $eventSearchService,
        protected MemberPermissions $memberPermissionGate,
        protected NotificationMessageRendering $messageRenderer,
        protected SavedSearchReader $savedSearchReader,
        protected RegistrationNotificationAudience $registrationNotifications,
        protected RegistrationConfirmationFactsReader $registrationConfirmationFacts,
    ) {}

    public function notifySubmissionReceived(Event $event): void
    {
        $recipients = $this->submissionRecipients($event);

        if ($recipients->isEmpty()) {
            return;
        }

        $this->dispatchForUsers($recipients, fn (User $user): NotificationDispatchData => $this->buildDispatchData(
            user: $user,
            trigger: NotificationTrigger::SubmissionReceived,
            titleKey: 'notifications.messages.submission_received.title',
            titleParams: ['title' => $event->title],
            bodyKey: 'notifications.messages.submission_received.body',
            actionUrl: route('notifications'),
            entityType: Event::class,
            entityId: $event->id,
            priority: NotificationPriority::Medium,
            fingerprint: 'submission-received:'.$event->id,
            meta: [
                'event_title' => $event->title,
                'event_slug' => $event->slug,
            ],
        ));
    }

    public function notifySubmissionApproved(Event $event): void
    {
        $recipients = $this->submissionRecipients($event);

        if ($recipients->isEmpty()) {
            return;
        }

        $this->dispatchForUsers($recipients, fn (User $user): NotificationDispatchData => $this->buildDispatchData(
            user: $user,
            trigger: NotificationTrigger::SubmissionApproved,
            titleKey: 'notifications.messages.submission_approved.title',
            titleParams: ['title' => $event->title],
            bodyKey: 'notifications.messages.submission_approved.body',
            bodyParams: ['timing' => $this->messageRenderer->eventTimingToken($event->starts_at?->toIso8601String(), $event->timezone)],
            actionUrl: route('events.show', $event),
            entityType: Event::class,
            entityId: $event->id,
            priority: NotificationPriority::High,
            fingerprint: 'submission-approved:'.$event->id,
        ));
    }

    public function notifySubmissionRejected(Event $event, ?string $note = null): void
    {
        $recipients = $this->submissionRecipients($event);

        if ($recipients->isEmpty()) {
            return;
        }

        $bodyKey = filled($note)
            ? 'notifications.messages.submission_rejected.body_with_note'
            : 'notifications.messages.submission_rejected.body';

        $bodyParams = filled($note) ? ['note' => $note] : [];

        $this->dispatchForUsers($recipients, fn (User $user): NotificationDispatchData => $this->buildDispatchData(
            user: $user,
            trigger: NotificationTrigger::SubmissionRejected,
            titleKey: 'notifications.messages.submission_rejected.title',
            titleParams: ['title' => $event->title],
            bodyKey: $bodyKey,
            bodyParams: $bodyParams,
            actionUrl: route('notifications'),
            entityType: Event::class,
            entityId: $event->id,
            priority: NotificationPriority::High,
            fingerprint: 'submission-rejected:'.$event->id.':'.sha1((string) $note),
            meta: ['note' => $note],
        ));
    }

    public function notifySubmissionNeedsChanges(Event $event, ?string $note = null): void
    {
        $recipients = $this->submissionRecipients($event);

        if ($recipients->isEmpty()) {
            return;
        }

        $bodyKey = filled($note)
            ? 'notifications.messages.submission_needs_changes.body_with_note'
            : 'notifications.messages.submission_needs_changes.body';

        $bodyParams = filled($note) ? ['note' => $note] : [];

        $this->dispatchForUsers($recipients, fn (User $user): NotificationDispatchData => $this->buildDispatchData(
            user: $user,
            trigger: NotificationTrigger::SubmissionNeedsChanges,
            titleKey: 'notifications.messages.submission_needs_changes.title',
            titleParams: ['title' => $event->title],
            bodyKey: $bodyKey,
            bodyParams: $bodyParams,
            actionUrl: route('notifications'),
            entityType: Event::class,
            entityId: $event->id,
            priority: NotificationPriority::High,
            fingerprint: 'submission-needs-changes:'.$event->id.':'.sha1((string) $note),
            meta: ['note' => $note],
        ));
    }

    public function notifySubmissionCancelled(Event $event, ?string $note = null): void
    {
        $recipients = $this->submissionRecipients($event);

        if ($recipients->isEmpty()) {
            return;
        }

        $bodyKey = filled($note)
            ? 'notifications.messages.submission_cancelled.body_with_note'
            : 'notifications.messages.submission_cancelled.body';

        $bodyParams = filled($note) ? ['note' => $note] : [];

        $this->dispatchForUsers($recipients, fn (User $user): NotificationDispatchData => $this->buildDispatchData(
            user: $user,
            trigger: NotificationTrigger::SubmissionCancelled,
            titleKey: 'notifications.messages.submission_cancelled.title',
            titleParams: ['title' => $event->title],
            bodyKey: $bodyKey,
            bodyParams: $bodyParams,
            actionUrl: route('notifications'),
            entityType: Event::class,
            entityId: $event->id,
            priority: NotificationPriority::Urgent,
            fingerprint: 'submission-cancelled:'.$event->id.':'.sha1((string) $note),
            meta: ['note' => $note],
        ));
    }

    public function notifySubmissionRemoderated(Event $event, ?string $note = null): void
    {
        $recipients = $this->submissionRecipients($event);

        if ($recipients->isEmpty()) {
            return;
        }

        $bodyKey = filled($note)
            ? 'notifications.messages.submission_remoderated.body_with_note'
            : 'notifications.messages.submission_remoderated.body';

        $bodyParams = filled($note) ? ['note' => $note] : [];

        $this->dispatchForUsers($recipients, fn (User $user): NotificationDispatchData => $this->buildDispatchData(
            user: $user,
            trigger: NotificationTrigger::SubmissionRemoderated,
            titleKey: 'notifications.messages.submission_remoderated.title',
            titleParams: ['title' => $event->title],
            bodyKey: $bodyKey,
            bodyParams: $bodyParams,
            actionUrl: route('notifications'),
            entityType: Event::class,
            entityId: $event->id,
            priority: NotificationPriority::Medium,
            fingerprint: 'submission-remoderated:'.$event->id.':'.sha1((string) $note),
            meta: ['note' => $note],
        ));
    }

    public function notifyPublication(Event $event): void
    {
        if (! $this->isPublicFutureEvent($event)) {
            return;
        }

        $this->notifyFollowedContentPublication($event);
        \App\Features\Events\EntryPoints\Jobs\NotifySavedSearchMatchesJob::dispatch((string) $event->getKey())->afterCommit();
        $this->notifyTrackedEventApproved($event);
    }

    public function notifyTrackedEventCancelled(Event $event, ?string $note = null): void
    {
        $trackedUsers = $this->trackedUsers($event);

        if ($trackedUsers->isEmpty()) {
            return;
        }

        $bodyKey = filled($note)
            ? 'notifications.messages.event_cancelled.body_with_note'
            : 'notifications.messages.event_cancelled.body';

        $bodyParams = ['timing' => $this->messageRenderer->eventTimingToken($event->starts_at?->toIso8601String(), $event->timezone)];

        if (filled($note)) {
            $bodyParams['note'] = $note;
        }

        $this->dispatchForUsers($trackedUsers, fn (User $user): NotificationDispatchData => $this->buildDispatchData(
            user: $user,
            trigger: NotificationTrigger::EventCancelled,
            titleKey: 'notifications.messages.event_cancelled.title',
            titleParams: ['title' => $event->title],
            bodyKey: $bodyKey,
            bodyParams: $bodyParams,
            actionUrl: route('events.show', $event),
            entityType: Event::class,
            entityId: $event->id,
            priority: NotificationPriority::Urgent,
            fingerprint: 'event-cancelled:'.$event->id.':'.sha1((string) $event->updated_at?->toIso8601String()),
            meta: ['note' => $note],
            bypassQuietHours: $this->startsWithinHours($event, 24),
        ));
    }

    public function notifyEventChangeAnnouncement(EventChangeAnnouncement $announcement): void
    {
        $announcement->loadMissing(['event', 'replacementEvent']);
        $event = $announcement->event;

        if (! $event instanceof Event) {
            return;
        }

        $recipients = $this->changeAnnouncementRecipients($event);

        if ($recipients->isEmpty()) {
            return;
        }

        $trigger = $this->announcementTrigger($announcement);
        $priority = $this->announcementPriority($announcement);
        $summary = trim((string) $announcement->message);

        if ($summary === '' && $announcement->update_type instanceof EventChangeType) {
            $summary = $announcement->update_type->label();
        }

        $this->dispatchForUsers($recipients, fn (User $user): NotificationDispatchData => $this->buildDispatchData(
            user: $user,
            trigger: $trigger,
            titleKey: $announcement->update_type === EventChangeType::Cancelled
                ? 'notifications.messages.event_cancelled.title'
                : 'notifications.messages.event_update.title',
            titleParams: ['title' => $event->title],
            bodyKey: 'notifications.messages.event_change.body',
            bodyParams: ['summary' => $summary],
            actionUrl: route('events.show', $event),
            entityType: Event::class,
            entityId: $event->id,
            priority: $priority,
            fingerprint: 'event-change:'.$announcement->id,
            meta: [
                'event_change_announcement_id' => $announcement->id,
                'event_change_type' => $announcement->update_type instanceof EventChangeType ? $announcement->update_type->value : (string) $announcement->update_type,
                'changed_fields' => data_get($announcement->metadata, 'changed_fields', []),
                'old_new_summary' => $this->announcementOldNewSummary($announcement),
                'replacement_event_id' => $announcement->replacement_event_id,
            ],
            bypassQuietHours: $priority === NotificationPriority::Urgent,
        ));
    }

    /**
     * @param  array<int, string>  $changedFields
     */
    public function notifyMaterialEventChange(Event $event, array $changedFields): void
    {
        if (! $this->isPublicFutureEvent($event)) {
            return;
        }

        $trigger = $this->materialChangeTrigger($changedFields);

        if (! $trigger instanceof NotificationTrigger) {
            return;
        }

        $trackedUsers = $this->trackedUsers($event);
        $registeredUsers = $this->registeredUsers($event);
        $trackedExcludingRegistered = $trackedUsers
            ->reject(fn (User $user): bool => $registeredUsers->contains('id', $user->id))
            ->values();

        if ($trackedExcludingRegistered->isNotEmpty()) {
            [$bodyKey, $bodyParams] = $this->materialChangeBodyDefinition($event, $trigger);

            $this->dispatchForUsers($trackedExcludingRegistered, fn (User $user): NotificationDispatchData => $this->buildDispatchData(
                user: $user,
                trigger: $trigger,
                titleKey: 'notifications.messages.event_update.title',
                titleParams: ['title' => $event->title],
                bodyKey: $bodyKey,
                bodyParams: $bodyParams,
                actionUrl: route('events.show', $event),
                entityType: Event::class,
                entityId: $event->id,
                priority: $this->materialChangePriority($trigger),
                fingerprint: 'event-update:'.$trigger->value.':'.$event->id.':'.sha1(implode('|', $changedFields).':'.$event->updated_at?->toIso8601String()),
                bypassQuietHours: $this->startsWithinHours($event, 24),
            ));
        }

        if ($registeredUsers->isNotEmpty()) {
            $this->dispatchForUsers($registeredUsers, fn (User $user): NotificationDispatchData => $this->buildDispatchData(
                user: $user,
                trigger: NotificationTrigger::RegistrationEventChanged,
                titleKey: 'notifications.messages.registration_event_changed.title',
                titleParams: ['title' => $event->title],
                bodyKey: 'notifications.messages.registration_event_changed.body',
                bodyParams: ['timing' => $this->messageRenderer->eventTimingToken($event->starts_at?->toIso8601String(), $event->timezone)],
                actionUrl: route('events.show', $event),
                entityType: Event::class,
                entityId: $event->id,
                priority: NotificationPriority::High,
                fingerprint: 'registration-event-changed:'.$event->id.':'.sha1(implode('|', $changedFields).':'.$event->updated_at?->toIso8601String()),
                bypassQuietHours: $this->startsWithinHours($event, 24),
            ));
        }
    }

    public function registrationConfirmed(string $registrationId): void
    {
        $facts = $this->registrationConfirmationFacts->find($registrationId);
        if (! $facts instanceof \App\Features\Registration\Api\Data\RegistrationConfirmationFacts) {
            return;
        }

        $user = User::query()->find($facts->userId);
        $event = Event::query()->find($facts->eventId);

        if (! $user instanceof User || ! $event instanceof Event) {
            return;
        }

        $this->dispatchForUsers([$user], fn (User $recipient): NotificationDispatchData => $this->buildDispatchData(
            user: $recipient,
            trigger: NotificationTrigger::RegistrationConfirmed,
            titleKey: 'notifications.messages.registration_confirmed.title',
            titleParams: ['title' => $event->title],
            bodyKey: 'notifications.messages.registration_confirmed.body',
            bodyParams: ['timing' => $this->messageRenderer->eventTimingToken($event->starts_at?->toIso8601String(), $event->timezone)],
            actionUrl: route('events.show', $event),
            entityType: Event::class,
            entityId: $event->id,
            priority: NotificationPriority::Medium,
            fingerprint: 'registration-confirmed:'.$facts->registrationId,
        ));
    }

    public function checkInConfirmed(string $checkinId): void
    {
        $facts = $this->registrationNotifications->checkInFacts($checkinId);

        if (! $facts instanceof \App\Features\Registration\Api\Data\EventCheckInFacts) {
            return;
        }

        $user = User::query()->find($facts->userId);
        $event = Event::query()->find($facts->eventId);

        if (! $user instanceof User || ! $event instanceof Event) {
            return;
        }

        $this->dispatchCheckInConfirmed($user, $event, $facts->id);
    }

    private function dispatchCheckInConfirmed(User $user, Event $event, string $checkinId): void
    {
        $this->dispatchForUsers([$user], fn (User $recipient): NotificationDispatchData => $this->buildDispatchData(
            user: $recipient,
            trigger: NotificationTrigger::CheckinConfirmed,
            titleKey: 'notifications.messages.checkin_confirmed.title',
            titleParams: ['title' => $event->title],
            bodyKey: 'notifications.messages.checkin_confirmed.body',
            actionUrl: route('events.show', $event),
            entityType: Event::class,
            entityId: $event->id,
            priority: NotificationPriority::Medium,
            fingerprint: 'checkin-confirmed:'.$checkinId,
        ));
    }

    public function dispatchDueReminderNotifications(?CarbonImmutable $now = null): void
    {
        $now ??= CarbonImmutable::now('UTC');

        $this->dispatchReminderWindow(NotificationTrigger::Reminder24Hours, $now->addHours(24), $now->addHours(24)->addMinutes(15));
        $this->dispatchReminderWindow(NotificationTrigger::Reminder2Hours, $now->addHours(2), $now->addHours(2)->addMinutes(15));
        $this->dispatchReminderWindow(NotificationTrigger::CheckinOpen, $now->addHours(2), $now->addHours(2)->addMinutes(15));
    }

    /**
     * @return Collection<int, User>
     */
    protected function submissionRecipients(Event $event): Collection
    {
        $recipients = collect();

        $submission = EventSubmission::where('event_id', $event->id)->latest('created_at')->first();

        if ($submission !== null && $submission->submitter_type === (new User)->getMorphClass() && Str::isUuid((string) $submission->submitter_id)) {
            $submitter = User::query()->find($submission->submitter_id);

            if ($submitter instanceof User) {
                $recipients->push($submitter);
            }
        }

        if ($event->institution) {
            $institutionAdmins = $this->usersWithSubjectPermission(
                MemberSubjectType::Institution,
                (string) $event->institution->getKey(),
                'event.update',
            );
            $recipients = $recipients->merge($institutionAdmins);
        }

        return $recipients
            ->filter(fn (mixed $user): bool => $user instanceof User)
            ->unique('id')
            ->values();
    }

    /**
     * @return Collection<int, User>
     */
    protected function changeAnnouncementRecipients(Event $event): Collection
    {
        $event->loadMissing(['institution', 'primaryOrganizerInvolvement.involveable', 'persons']);

        $recipients = collect()
            ->merge($this->trackedUsers($event))
            ->merge($this->submissionRecipients($event))
            ->merge($this->usersWithSubjectPermission(MemberSubjectType::Event, (string) $event->getKey(), 'event.update'))
            ->merge(User::query()->whereHas('globalRoles', fn ($query) => $query->whereIn('name', ['moderator', 'super_admin']))->get());

        if ($event->institution instanceof Institution) {
            $recipients = $recipients->merge(
                $this->usersWithSubjectPermission(
                    MemberSubjectType::Institution,
                    (string) $event->institution->getKey(),
                    'event.update',
                )
            );
        }

        if ($event->organizer instanceof Institution) {
            $recipients = $recipients->merge(
                $this->usersWithSubjectPermission(
                    MemberSubjectType::Institution,
                    (string) $event->organizer->getKey(),
                    'event.update',
                )
            );
        }

        if ($event->organizer instanceof Person) {
            $recipients = $recipients->merge(
                $this->usersWithSubjectPermission(
                    MemberSubjectType::Person,
                    (string) $event->organizer->getKey(),
                    'event.update',
                )
            );
        }

        foreach ($event->persons as $person) {
            $recipients = $recipients->merge(
                $this->usersWithSubjectPermission(
                    MemberSubjectType::Person,
                    (string) $person->getKey(),
                    'event.update',
                )
            );
        }

        return $recipients
            ->filter(fn (mixed $user): bool => $user instanceof User)
            ->unique('id')
            ->values();
    }

    /**
     * @return Collection<int, User>
     */
    protected function trackedUsers(Event $event): Collection
    {
        $registrationUserIds = $this->registrationNotifications->activeRegistrantUserIds((string) $event->id);
        $registrations = $registrationUserIds === []
            ? collect()
            : $this->usersByIds($registrationUserIds);

        $users = $registrations;

        foreach ($event->savedBy()->where('bookmarker_type', (new User)->getMorphClass())->lazyById(500)->chunk(500) as $bookmarks) {
            $users = $users->merge($this->usersByIds($bookmarks->pluck('bookmarker_id')->all()));
        }

        foreach ($event->goingBy()->where('responder_type', (new User)->getMorphClass())->lazyById(500)->chunk(500) as $responses) {
            $users = $users->merge($this->usersByIds($responses->pluck('responder_id')->all()));
        }

        return $users->unique('id')->values();
    }

    /**
     * @return Collection<int, User>
     */
    protected function registeredUsers(Event $event): Collection
    {
        $registrationUserIds = $this->registrationNotifications->activeRegistrantUserIds((string) $event->id);

        if ($registrationUserIds === []) {
            return collect();
        }

        return $this->usersByIds($registrationUserIds)
            ->filter(fn (mixed $user): bool => $user instanceof User)
            ->unique('id')
            ->values();
    }

    protected function notifyTrackedEventApproved(Event $event): void
    {
        $trackedUsers = $this->trackedUsers($event);

        if ($trackedUsers->isEmpty()) {
            return;
        }

        $this->dispatchForUsers($trackedUsers, fn (User $user): NotificationDispatchData => $this->buildDispatchData(
            user: $user,
            trigger: NotificationTrigger::EventApproved,
            titleKey: 'notifications.messages.event_approved.title',
            titleParams: ['title' => $event->title],
            bodyKey: 'notifications.messages.event_approved.body',
            bodyParams: ['timing' => $this->messageRenderer->eventTimingToken($event->starts_at?->toIso8601String(), $event->timezone)],
            actionUrl: route('events.show', $event),
            entityType: Event::class,
            entityId: $event->id,
            priority: NotificationPriority::Medium,
            fingerprint: 'event-approved:'.$event->id.':'.sha1((string) $event->updated_at?->toIso8601String()),
        ));
    }

    protected function notifyFollowedContentPublication(Event $event): void
    {
        $this->dispatchFollowedEntityNotifications(
            trigger: NotificationTrigger::FollowedPersonEvent,
            event: $event,
            followables: $event->personKeyPeople
                ->pluck('person')
                ->filter()
                ->unique('id')
                ->values(),
            labelResolver: static fn (mixed $person): ?string => $person?->name,
        );

        if ($event->institution !== null) {
            $this->dispatchFollowedEntityNotifications(
                trigger: NotificationTrigger::FollowedInstitutionEvent,
                event: $event,
                followables: collect([$event->institution]),
                labelResolver: static fn (mixed $institution): ?string => $institution?->name,
            );
        }

        $this->dispatchFollowedEntityNotifications(
            trigger: NotificationTrigger::FollowedSeriesEvent,
            event: $event,
            followables: $event->series()->get(),
            labelResolver: static fn (mixed $series): ?string => $series?->title,
        );

        $references = $event->references()
            ->get()
            ->unique('id')
            ->values();

        $this->dispatchFollowedEntityNotifications(
            trigger: NotificationTrigger::FollowedReferenceEvent,
            event: $event,
            followables: $references,
            labelResolver: static fn (mixed $reference): ?string => $reference?->title,
        );
    }

    public function notifySavedSearchMatches(Event $event): void
    {
        if (! $this->isPublicFutureEvent($event)) {
            return;
        }

        $matchesByUser = [];
        $previousUserId = null;

        foreach ($this->savedSearchReader->notificationCandidates() as $savedSearch) {
            if ($savedSearch->userType !== (new User)->getMorphClass() || ! Str::isUuid($savedSearch->userId)) {
                continue;
            }

            if ($previousUserId !== $savedSearch->userId && count($matchesByUser) >= 500) {
                $this->dispatchSavedSearchMatches($event, $matchesByUser);
                $matchesByUser = [];
            }

            $previousUserId = $savedSearch->userId;

            if ($this->savedSearchMatchesEvent($savedSearch, $event)) {
                $matchesByUser[$savedSearch->userId][] = $savedSearch;
            }
        }

        $this->dispatchSavedSearchMatches($event, $matchesByUser);
    }

    /** @param array<string, list<SavedSearchSnapshot>> $matchesByUser */
    private function dispatchSavedSearchMatches(Event $event, array $matchesByUser): void
    {
        foreach ($this->usersByIds(array_keys($matchesByUser)) as $user) {
            $searches = $matchesByUser[(string) $user->getKey()];
            $searchNames = collect($searches)->pluck('name')->values()->all();

            $this->dispatchForUsers([$user], fn (User $recipient): NotificationDispatchData => $this->buildDispatchData(
                user: $recipient,
                trigger: NotificationTrigger::SavedSearchMatch,
                titleKey: 'notifications.messages.saved_search_match.title',
                titleParams: ['title' => $event->title],
                bodyKey: 'notifications.messages.saved_search_match.body',
                bodyParams: [
                    'searches' => implode(', ', array_slice($searchNames, 0, 3)),
                ],
                actionUrl: route('events.show', $event),
                entityType: Event::class,
                entityId: $event->id,
                priority: NotificationPriority::Low,
                forcedCadence: $this->fastestSavedSearchCadence($searches),
                fingerprint: 'saved-search-match:'.$event->id.':'.$user->id,
                meta: [
                    'saved_search_ids' => collect($searches)->pluck('id')->all(),
                    'saved_search_names' => $searchNames,
                ],
            ));
        }
    }

    /**
     * @param  Collection<int, mixed>  $followables
     * @param  callable(mixed): ?string  $labelResolver
     */
    protected function dispatchFollowedEntityNotifications(
        NotificationTrigger $trigger,
        Event $event,
        Collection $followables,
        callable $labelResolver,
    ): void {
        $users = [];
        $engagementReader = app(SubjectFollows::class);

        foreach ($followables as $followable) {
            if (! $followable instanceof Person
                && ! $followable instanceof Institution
                && ! $followable instanceof Reference
                && ! $followable instanceof Series) {
                continue;
            }

            $subjectType = match (true) {
                $followable instanceof Person => EngagementSubjectType::Person,
                $followable instanceof Institution => EngagementSubjectType::Institution,
                $followable instanceof Reference => EngagementSubjectType::Reference,
                $followable instanceof Series => EngagementSubjectType::Series,
            };

            $followerIds = $engagementReader->followerAccountIds(
                $subjectType,
                (string) $followable->getKey(),
            );

            if ($followerIds === []) {
                continue;
            }

            $label = $labelResolver($followable);
            $followers = $this->usersByIds($followerIds);

            foreach ($followers as $follower) {
                $users[$follower->id]['user'] = $follower;

                if (is_string($label) && $label !== '') {
                    $users[$follower->id]['labels'][$label] = $label;
                }
            }
        }

        foreach ($users as $match) {
            /** @var User $user */
            $user = $match['user'];
            $labels = array_values($match['labels'] ?? []);

            $this->dispatchForUsers([$user], fn (User $recipient): NotificationDispatchData => $this->buildDispatchData(
                user: $recipient,
                trigger: $trigger,
                titleKey: 'notifications.messages.followed_content.title',
                titleParams: ['title' => $event->title],
                bodyKey: 'notifications.messages.followed_content.body',
                bodyParams: [
                    'matches' => implode(', ', array_slice($labels, 0, 3)),
                    'timing' => $this->messageRenderer->eventTimingToken($event->starts_at?->toIso8601String(), $event->timezone),
                ],
                actionUrl: route('events.show', $event),
                entityType: Event::class,
                entityId: $event->id,
                priority: NotificationPriority::Low,
                fingerprint: 'followed-content:'.$trigger->value.':'.$event->id.':'.$user->id,
                meta: ['matched_entities' => $labels],
            ));
        }
    }

    protected function savedSearchMatchesEvent(SavedSearchSnapshot $savedSearch, Event $event): bool
    {
        $filters = is_array($savedSearch->filters) ? $savedSearch->filters : [];
        $filters['matching_event_id'] = (string) $event->getKey();
        $query = is_string($savedSearch->query) ? $savedSearch->query : null;
        $nearby = $savedSearch->lat !== null && $savedSearch->lng !== null && $savedSearch->radiusKm !== null;

        $selection = $this->eventSearchService->selectPage(
            query: $query,
            filters: $filters,
            perPage: 1,
            sort: $nearby ? 'distance' : 'time',
            lat: $nearby ? $savedSearch->lat : null,
            lng: $nearby ? $savedSearch->lng : null,
            radiusKm: $nearby ? $savedSearch->radiusKm : null,
            page: 1,
        );

        return in_array((string) $event->getKey(), $selection->eventIds, true);
    }

    /**
     * @param  array<int, SavedSearchSnapshot>  $savedSearches
     */
    protected function fastestSavedSearchCadence(array $savedSearches): NotificationCadence
    {
        $cadences = collect($savedSearches)
            ->map(fn (SavedSearchSnapshot $savedSearch): NotificationCadence => NotificationCadence::tryFrom((string) $savedSearch->notify) ?? NotificationCadence::Daily)
            ->values();

        if ($cadences->contains(NotificationCadence::Instant)) {
            return NotificationCadence::Instant;
        }

        if ($cadences->contains(NotificationCadence::Daily)) {
            return NotificationCadence::Daily;
        }

        if ($cadences->contains(NotificationCadence::Weekly)) {
            return NotificationCadence::Weekly;
        }

        return NotificationCadence::Off;
    }

    /**
     * @param  array<int, string>  $changedFields
     */
    protected function materialChangeTrigger(array $changedFields): ?NotificationTrigger
    {
        if (in_array('venue_id', $changedFields, true) || in_array('space_id', $changedFields, true)) {
            return NotificationTrigger::EventVenueChanged;
        }

        if (array_intersect($changedFields, ['starts_at', 'ends_at', 'timezone', 'title'])) {
            return NotificationTrigger::EventScheduleChanged;
        }

        return null;
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    protected function materialChangeBodyDefinition(Event $event, NotificationTrigger $trigger): array
    {
        return match ($trigger) {
            NotificationTrigger::EventVenueChanged => [
                'notifications.messages.event_venue_changed.body',
                ['timing' => $this->messageRenderer->eventTimingToken($event->starts_at?->toIso8601String(), $event->timezone)],
            ],
            default => [
                'notifications.messages.event_schedule_changed.body',
                ['timing' => $this->messageRenderer->eventTimingToken($event->starts_at?->toIso8601String(), $event->timezone)],
            ],
        };
    }

    protected function materialChangePriority(NotificationTrigger $trigger): NotificationPriority
    {
        return $trigger === NotificationTrigger::EventVenueChanged
            ? NotificationPriority::High
            : NotificationPriority::High;
    }

    protected function announcementTrigger(EventChangeAnnouncement $announcement): NotificationTrigger
    {
        return match ($announcement->update_type) {
            EventChangeType::Cancelled => NotificationTrigger::EventCancelled,
            EventChangeType::Postponed,
            EventChangeType::RescheduledEarlier,
            EventChangeType::RescheduledLater,
            EventChangeType::ScheduleChanged => NotificationTrigger::EventScheduleChanged,
            EventChangeType::LocationChanged => NotificationTrigger::EventVenueChanged,
            EventChangeType::ReplacementLinked => NotificationTrigger::EventReplacementLinked,
            default => NotificationTrigger::EventDetailsChanged,
        };
    }

    protected function announcementPriority(EventChangeAnnouncement $announcement): NotificationPriority
    {
        if ($announcement->severity === EventChangeSeverity::Urgent) {
            return NotificationPriority::Urgent;
        }

        if ($announcement->severity === EventChangeSeverity::High) {
            return NotificationPriority::High;
        }

        return NotificationPriority::Medium;
    }

    /**
     * @return array<string, mixed>
     */
    protected function announcementOldNewSummary(EventChangeAnnouncement $announcement): array
    {
        return [
            'before' => data_get($announcement->metadata, 'before_snapshot'),
            'after' => data_get($announcement->metadata, 'after_snapshot'),
        ];
    }

    protected function dispatchReminderWindow(
        NotificationTrigger $trigger,
        CarbonImmutable $windowStart,
        CarbonImmutable $windowEnd,
    ): void {
        $matchingOccurrences = fn ($query) => $query
            ->whereIn('status', ['scheduled', 'published', 'live', 'delayed'])
            ->whereIn('visibility', Event::PUBLIC_SCHEDULE_VISIBILITIES)
            ->whereBetween('starts_at', [$windowStart->utc(), $windowEnd->utc()]);

        $events = Event::query()
            ->whereNotNull('published_at')
            ->whereIn('status', Event::ENGAGEABLE_STATUSES)
            ->where('visibility', EventVisibility::Public)
            ->whereHas('occurrences', $matchingOccurrences)
            ->with(['occurrences' => $matchingOccurrences])
            ->lazyById(100);

        foreach ($events as $event) {
            $userIds = $this->trackedReminderUserIds($event);

            if ($userIds === []) {
                continue;
            }

            $titleKey = match ($trigger) {
                NotificationTrigger::Reminder24Hours => 'notifications.messages.reminder_24_hours.title',
                NotificationTrigger::Reminder2Hours => 'notifications.messages.reminder_2_hours.title',
                default => 'notifications.messages.checkin_open.title',
            };

            $bodyKey = match ($trigger) {
                NotificationTrigger::Reminder24Hours => 'notifications.messages.reminder_24_hours.body',
                NotificationTrigger::Reminder2Hours => 'notifications.messages.reminder_2_hours.body',
                default => 'notifications.messages.checkin_open.body',
            };

            foreach ($event->occurrences as $occurrence) {
                $startsAt = $occurrence->starts_at;

                if ($startsAt === null) {
                    continue;
                }

                foreach (array_chunk($userIds, 200) as $chunk) {
                    $users = User::query()->whereKey($chunk)->get();
    
                    $this->dispatchForUsers($users, fn (User $user): NotificationDispatchData => $this->buildDispatchData(
                        user: $user,
                        trigger: $trigger,
                        titleKey: $titleKey,
                        titleParams: ['title' => $event->title],
                        bodyKey: $bodyKey,
                        bodyParams: ['timing' => $this->messageRenderer->eventTimingToken($startsAt->toIso8601String(), $event->timezone)],
                        actionUrl: route('events.show', $event),
                        entityType: Event::class,
                        entityId: $event->id,
                        priority: $trigger === NotificationTrigger::Reminder24Hours ? NotificationPriority::Medium : NotificationPriority::Urgent,
                        fingerprint: 'reminder:'.$trigger->value.':'.$event->id.':'.$occurrence->getKey().':'.$startsAt->timestamp,
                        bypassQuietHours: $trigger !== NotificationTrigger::Reminder24Hours,
                    ));
                }
            }
        }
    }

    /** @return list<string> */
    protected function trackedReminderUserIds(Event $event): array
    {
        $goingIds = $event->goingBy()
            ->where('responder_type', (new User)->getMorphClass())
            ->pluck('responder_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();

        return array_values(array_unique([
            ...$goingIds,
            ...$this->registrationNotifications->activeRegistrantUserIds((string) $event->getKey()),
        ]));
    }

    /**
     * @param  iterable<int, User>  $users
     * @param  callable(User): NotificationDispatchData  $builder
     */
    protected function dispatchForUsers(iterable $users, callable $builder): void
    {
        collect($users)
            ->unique('id')
            ->values()
            ->each(function (User $user) use ($builder): void {
                $data = $this->withUserLocale($user, fn (): NotificationDispatchData => $builder($user));

                $family = NotificationCatalog::triggerDefinition($data->trigger)['family'];

                $meta = $data->meta;
                if ($data->fingerprint !== null && $data->fingerprint !== '') {
                    $meta['fingerprint'] = $data->fingerprint;
                }

                $payload = new InAppNotificationPayload(
                    pendingNotificationId: (string) Str::uuid(),
                    family: $family,
                    trigger: $data->trigger,
                    priority: $data->priority,
                    title: $data->title,
                    body: $data->body,
                    actionUrl: $data->actionUrl,
                    entityType: $data->entityType,
                    entityId: $data->entityId,
                    occurredAt: $data->occurredAt?->toIso8601String(),
                    meta: $meta,
                );

                $this->notificationDispatch->sendInAppToAccount($user, $payload);
            });
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    protected function withUserLocale(User $user, callable $callback): mixed
    {
        $originalLocale = app()->getLocale();
        app()->setLocale($user->preferredLocale());

        try {
            return $callback();
        } finally {
            app()->setLocale($originalLocale);
        }
    }

    /**
     * @param  array<string, mixed>  $titleParams
     * @param  array<string, mixed>  $bodyParams
     * @param  array<string, mixed>  $meta
     */
    protected function buildDispatchData(
        User $user,
        NotificationTrigger $trigger,
        string $titleKey,
        array $titleParams = [],
        string $bodyKey = 'notifications.messages.submission_received.body',
        array $bodyParams = [],
        ?string $actionUrl = null,
        ?string $entityType = null,
        ?string $entityId = null,
        NotificationPriority $priority = NotificationPriority::Medium,
        ?NotificationCadence $forcedCadence = null,
        ?string $fingerprint = null,
        array $meta = [],
        ?CarbonImmutable $occurredAt = null,
        bool $bypassQuietHours = false,
    ): NotificationDispatchData {
        $render = [
            'title' => [
                'key' => $titleKey,
                'params' => $titleParams,
            ],
            'body' => [
                'key' => $bodyKey,
                'params' => $bodyParams,
            ],
        ];
        $timezone = array_key_exists('timing', $titleParams) || array_key_exists('timing', $bodyParams)
            ? $user->preferredTimezone()
            : null;

        return new NotificationDispatchData(
            trigger: $trigger,
            title: $this->messageRenderer->renderDefinition($render['title'], $timezone),
            body: $this->messageRenderer->renderDefinition($render['body'], $timezone),
            actionUrl: $actionUrl,
            entityType: $entityType,
            entityId: $entityId,
            priority: $priority,
            forcedCadence: $forcedCadence,
            fingerprint: $fingerprint,
            meta: $meta,
            occurredAt: $occurredAt,
            bypassQuietHours: $bypassQuietHours,
            render: $render,
        );
    }

    protected function isPublicFutureEvent(Event $event): bool
    {
        return $event->published_at !== null
            && (string) $event->status === 'approved'
            && $event->visibility === EventVisibility::Public
            && $event->starts_at !== null
            && $event->starts_at->isFuture();
    }

    protected function startsWithinHours(Event $event, int $hours): bool
    {
        return $event->starts_at !== null
            && $event->starts_at->isBetween(now(), now()->addHours($hours));
    }

    /**
     * @return Collection<int, User>
     */
    private function usersWithSubjectPermission(MemberSubjectType $subjectType, string $subjectId, string $permission): Collection
    {
        $accountIds = $this->memberPermissionGate->subjectMembersWithPermission($subjectType, $subjectId, $permission);

        if ($accountIds === []) {
            return collect();
        }

        $order = array_flip($accountIds);

        return $this->usersByIds($accountIds)
            ->sortBy(static fn (User $user): int => $order[(string) $user->getKey()] ?? PHP_INT_MAX)
            ->values();
    }

    /**
     * @param  array<array-key, mixed>  $ids
     * @return Collection<int, User>
     */
    private function usersByIds(array $ids): Collection
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id))));
        $users = collect();

        foreach (array_chunk($ids, 500) as $chunk) {
            $users = $users->merge(User::query()->whereKey($chunk)->get());
        }

        return $users->values();
    }
}
