<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Submission;

use AIArmada\Events\Data\EventVisibility;
use AIArmada\Events\Data\ScheduleKind;
use AIArmada\Events\Features\Catalog\Models\Event as PackageEvent;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\States\OccurrenceStatus\Scheduled;
use AIArmada\Events\Features\Governance\Actions\CreateScopedEventSubmissionAction;
use AIArmada\Events\Features\Governance\Models\EventSubmission as PackageEventSubmission;
use App\Features\Events\Actions\Authoring\SyncEventAssociationsAction;
use App\Features\Events\Actions\Scheduling\ResolveInstitutionalPrayerSlotGroupAction;
use App\Features\Events\Api\EventAuthoring;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Models\User;
use Illuminate\Support\Arr;
use RuntimeException;

final readonly class PersistNewEventSubmissionAction
{
    public function __construct(
        private EventAuthoring $authoring,
        private ResolveInstitutionalPrayerSlotGroupAction $groupResolver,
        private PersistOccurrenceSubmissionAction $persistOccurrence,
        private SyncEventAssociationsAction $syncAssociations,
        private CreateScopedEventSubmissionAction $submissions,
    ) {}

    /**
     * @return array{event: PackageEvent, session: null, occurrence: EventOccurrence, submission: PackageEventSubmission, grouped: bool, parent_created: bool, occurrence_pending_review: bool}
     */
    public function handle(ValidatedEventSubmission $submission): array
    {
        $groupIdentity = $this->groupResolver->identity($submission);
        $event = $groupIdentity === null ? null : $this->groupResolver->findExisting($groupIdentity);
        $parentCreated = ! $event instanceof PackageEvent;
        $canPublishUpdate = $submission->submitter instanceof User
            && ($submission->submitter->canPublishDirectoryUpdates()
                || ($event instanceof Event && \Illuminate\Support\Facades\Gate::forUser($submission->submitter)->allows('publishChange', $event)));
        $occurrencePendingReview = ! $parentCreated
            && (! $submission->autoApproved || ! $canPublishUpdate)
            && (string) $event->status === 'approved';

        if ($parentCreated) {
            $event = $this->createParent($submission, $groupIdentity);
        } elseif (! $occurrencePendingReview) {
            $this->storeGroupIdentity($event, $groupIdentity);
        }

        $occurrence = $this->persistOccurrence->handle(
            event: $event,
            submission: $submission,
            pendingReview: $occurrencePendingReview,
            groupIdentity: $groupIdentity,
        );

        if (! $occurrencePendingReview) {
            if (! $event->forceFill([
                'schedule_kind' => $event->occurrences()->whereState('status', Scheduled::class)->count() > 1
                    ? ScheduleKind::CustomChain
                    : ScheduleKind::Single,
            ])->save()) {
                throw new RuntimeException('Event schedule kind was not saved.');
            }
        }

        $joinsPendingParent = ! $parentCreated && (string) $event->status === 'pending';

        $submissionData = [
            'submitter_name' => $submission->state['submitter_name'] ?? $submission->submitter?->getAttribute('name'),
            'occurrence_title' => $occurrence->title,
            'submission_kind' => $parentCreated || $joinsPendingParent ? 'event' : 'occurrence',
        ];

        if ($groupIdentity !== null) {
            $submissionData['submission_group_key'] = $groupIdentity['key'];
        }

        if (isset($submission->state['notes'])) {
            $submissionData['notes'] = $submission->state['notes'];
        }

        $eventSubmission = $this->submissions->handle($occurrence, $submission->submitter, $submissionData);

        return [
            'event' => $event,
            'session' => null,
            'occurrence' => $occurrence,
            'submission' => $eventSubmission,
            'grouped' => $groupIdentity !== null,
            'parent_created' => $parentCreated,
            'occurrence_pending_review' => $occurrencePendingReview,
        ];
    }

    /**
     * @param  array{key: string, institution_id: string, category_ids: list<string>, prayer_slot: string, title: string, slug_title: string}|null  $groupIdentity
     */
    private function createParent(ValidatedEventSubmission $submission, ?array $groupIdentity): PackageEvent
    {
        $state = $submission->state;
        $title = $groupIdentity['title'] ?? (string) $state['title'];
        $metadata = $groupIdentity === null
            ? null
            : ['public_submission_group' => Arr::only($groupIdentity, ['key', 'institution_id', 'category_ids', 'prayer_slot'])];

        $event = Event::query()->create(array_merge([
            'title' => $title,
            'slug' => $this->authoring->eventSlug(
                $groupIdentity['slug_title'] ?? $title,
                null,
                $submission->timezone,
            ),
            'description' => null,
            'summary' => null,
            'timezone' => $submission->timezone,
            'institution_id' => $submission->targetInstitutionId,
            'default_venue_id' => null,
            'event_url' => null,
            'live_url' => null,
            'visibility' => $state['visibility'] ?? EventVisibility::Public->value,
            'schedule_kind' => ScheduleKind::Single,
            'metadata' => $metadata,
        ], $submission->autoApproved ? ['status' => 'pending'] : []));

        if (! $event->exists) {
            throw new RuntimeException('Event parent was not created.');
        }

        $primaryOrganizer = $groupIdentity === null
            ? $submission->primaryOrganizer
            : Institution::query()->find($groupIdentity['institution_id']) ?? $submission->primaryOrganizer;

        $this->authoring->syncPrimaryOrganizer(
            (string) $event->getKey(),
            $primaryOrganizer->getMorphClass(),
            (string) $primaryOrganizer->getKey(),
        );
        $event->unsetRelation('primaryOrganizerInvolvement');

        if ($groupIdentity !== null) {
            $this->authoring->syncEventClassifications($event->getMorphClass(), (string) $event->getKey(), [
                'event_category_ids' => $groupIdentity['category_ids'],
            ]);
        } else {
            $this->authoring->syncEventClassifications($event->getMorphClass(), (string) $event->getKey(), $submission->state);
        }

        if (is_array($state['series_ids'] ?? null) && $state['series_ids'] !== []) {
            $this->syncAssociations->syncSeries($event, array_values(array_filter($state['series_ids'], is_string(...))));
        }

        return $event;
    }

    /**
     * @param  array{key: string, institution_id: string, category_ids: list<string>, prayer_slot: string, title: string, slug_title: string}  $groupIdentity
     */
    private function storeGroupIdentity(PackageEvent $event, array $groupIdentity): void
    {
        $metadata = $event->metadata ?? [];
        $metadata['public_submission_group'] = Arr::only($groupIdentity, [
            'key',
            'institution_id',
            'category_ids',
            'prayer_slot',
        ]);

        if (! $event->forceFill(['metadata' => $metadata])->save()) {
            throw new RuntimeException('Event group identity was not saved.');
        }
    }
}
