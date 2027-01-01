<?php

namespace App\Features\Events\Actions\Changes;

use AIArmada\Events\Features\Venues\Models\VenueSpace;
use App\Features\Events\Actions\Discovery\SyncEventSearchIndexAction;
use App\Features\Events\Api\Enums\EventChangeType;
use App\Features\Events\Api\EventAuthoring;
use App\Features\Events\Api\EventChangePublisher;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventChangeAnnouncement;
use App\Features\Events\Models\EventChangeNoticeDelivery;
use App\Features\Events\Services\EventChangeCoordinator;
use App\Features\Events\Services\EventChangeNoticeOutbox;
use App\Features\Events\Services\PackageEventChangeGuard;
use App\Features\ShareTracking\Api\ParticipationOutcomeReversals;
use App\Platform\Models\MorphModelResolver;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;
use ValueError;

final readonly class PublishEventChangeAnnouncementAction implements EventChangePublisher
{
    public function __construct(
        private EventAuthoring $authoring,
        private EventChangeCoordinator $coordinator,
        private PackageEventChangeGuard $guard,
        private ParticipationOutcomeReversals $participationReversals,
        private EventChangeNoticeOutbox $noticeOutbox,
    ) {}

    /**
     * @param  array<string, mixed>  $changes
     */
    public function publish(
        string $eventId,
        string $actorId,
        EventChangeType|string $type,
        ?string $publicMessage,
        ?string $internalNote = null,
        ?string $replacementEventId = null,
        array $changes = [],
        bool $notify = true,
        ?string $severity = null,
    ): string {
        if (! Str::isUuid($eventId) || ! Str::isUuid($actorId) || ($replacementEventId !== null && ! Str::isUuid($replacementEventId))) {
            throw ValidationException::withMessages(['event_id' => __('The selected event or actor is invalid.')]);
        }

        $event = Event::query()->withoutOwnerScope()->findOrFail($eventId);
        $actor = MorphModelResolver::resolve('user')::query()->findOrFail($actorId);
        abort_unless($actor instanceof Authenticatable, 404);
        if (! Gate::forUser($actor)->allows('publishChange', $event)) {
            throw new AuthorizationException;
        }
        $type = $type instanceof EventChangeType
            ? $type
            : EventChangeType::from($type);

        return DB::transaction(function () use ($eventId, $actor, $type, $publicMessage, $internalNote, $replacementEventId, $changes, $severity, $notify): string {
            if ($replacementEventId !== null) {
                DB::selectOne('SELECT pg_advisory_xact_lock(hashtext(?))', ['event-replacement-link']);
            }

            $ids = $replacementEventId === null ? [$eventId] : array_values(array_unique([$eventId, $replacementEventId]));
            $events = Event::query()->withoutOwnerScope()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $event = $events->get($eventId);
            $replacementEvent = $replacementEventId === null ? null : $events->get($replacementEventId);

            abort_unless($event instanceof Event && ($replacementEventId === null || $replacementEvent instanceof Event), 404);
            Gate::forUser($actor)->authorize('publishChange', $event);
            if ($replacementEvent instanceof Event) {
                Gate::forUser($actor)->authorize('linkReplacement', $event);
                Gate::forUser($actor)->authorize('update', $replacementEvent);
            }

            if (($type === EventChangeType::ReplacementLinked && $replacementEvent === null)
                || ($replacementEvent !== null && ! in_array($type, [EventChangeType::ReplacementLinked, EventChangeType::Cancelled, EventChangeType::Postponed], true))) {
                throw ValidationException::withMessages(['replacement_event_id' => __('Choose a valid replacement and original event outcome.')]);
            }

            if ($replacementEvent instanceof Event) {
                $disposition = $type === EventChangeType::Postponed ? 'postponed' : 'cancelled';
                $matching = $event->matchingFinalizedReplacement((string) $replacementEvent->getKey(), $disposition);

                if ($matching instanceof EventChangeAnnouncement) {
                    return (string) $matching->getKey();
                }
            }

            $this->validateReplacementEvent($event, $replacementEvent);

            $mutationType = $type === EventChangeType::ReplacementLinked
                ? EventChangeType::Cancelled
                : $type;
            $severity = is_string($severity) && $severity !== ''
                ? $severity
                : $this->defaultSeverity($event, $mutationType, $changes);

            if (! in_array($severity, ['info', 'high', 'urgent'], true)) {
                throw new ValueError("Invalid event change severity [{$severity}].");
            }

            $event->loadMissing($this->snapshotRelations());
            if ($changes !== [] && in_array($type, [EventChangeType::Cancelled, EventChangeType::Postponed, EventChangeType::ReplacementLinked], true)) {
                throw ValidationException::withMessages(['changes' => __('Publish event edits separately from lifecycle changes.')]);
            }

            $message = $this->publicMessage($type, $publicMessage, $replacementEvent);
            if ($replacementEvent === null && in_array($type, [EventChangeType::Cancelled, EventChangeType::Postponed], true)) {
                $latest = $event->latestPublishedChangeAnnouncement;
                if ($latest instanceof EventChangeAnnouncement
                    && $latest->update_type === $type
                    && $latest->replacement_event_id === null
                    && $latest->created_by_id === $actor->getAuthIdentifier()
                    && $latest->message === $message
                    && $latest->notes === $internalNote
                    && $latest->severity->value === $severity
                    && ($type === EventChangeType::Cancelled ? (string) $event->status === 'cancelled' : (string) $event->status === 'approved')
                    && ! $event->occurrences()->whereIn('status', ['scheduled', 'published', 'live', 'delayed', 'rescheduled'])->exists()) {
                    return (string) $latest->getKey();
                }
            }

            $before = $this->coordinator->prepare($event);
            $beforeSnapshot = $this->snapshot($event);
            $changedFields = $this->guard->duringReviewedChange($event, fn (): array => $this->authoring->applyChangeAnnouncementMutations(
                (string) $event->getKey(),
                $mutationType->value,
                $changes,
            ));
            $event->refresh();
            $event->loadMissing($this->snapshotRelations());

            if ($changes !== []) {
                $assessment = $this->coordinator->assessPersisted($event, $before, $this->coordinator->prepare($event));
                $this->coordinator->assertAllowed($assessment, confirmed: true);
                $changedFields = array_merge($changedFields, $assessment->changedFields);
            }

            if ($mutationType === EventChangeType::Cancelled && ($beforeSnapshot['status'] ?? null) !== 'cancelled') {
                $this->participationReversals->reverse(
                    'event',
                    (string) $event->getKey(),
                    (string) $actor->getKey(),
                    'event_cancelled',
                );
            }

            $afterSnapshot = $this->snapshot($event);
            $changedFields = array_values(array_unique(array_filter($changedFields)));

            $announcementId = $this->authoring->createChangeAnnouncement([
                'event_id' => (string) $event->getKey(),
                'replacement_event_id' => $replacementEvent instanceof Event ? (string) $replacementEvent->getKey() : null,
                'created_by_type' => $actor->getMorphClass(),
                'created_by_id' => (string) $actor->getKey(),
                'update_type' => $type->value,
                'severity' => $severity,
                'message' => $message,
                'title' => mb_substr($message, 0, 255),
                'notes' => $internalNote,
                'metadata' => [
                    'changed_fields' => $changedFields,
                    'before_snapshot' => $beforeSnapshot,
                    'after_snapshot' => $afterSnapshot,
                ],
                'published_at' => now()->toDateTimeString(),
                'visibility' => 'public',
            ]);

            $eventId = (string) $event->getKey();
            DB::afterCommit(static fn () => app(SyncEventSearchIndexAction::class)->handle($eventId));

            if ($notify) {
                $deliveryId = $this->noticeOutbox->schedule(
                    announcementId: $announcementId,
                    eventId: $eventId,
                    ownerType: $event->owner_type,
                    ownerId: $event->owner_id,
                    kind: EventChangeNoticeDelivery::KIND_ANNOUNCEMENT,
                );
                $this->noticeOutbox->dispatchAfterCommit($deliveryId);
            }

            return $announcementId;
        });
    }

    /**
     * @throws ValidationException
     */
    private function validateReplacementEvent(Event $event, ?Event $replacementEvent): void
    {
        if (! $replacementEvent instanceof Event) {
            return;
        }

        if ((string) $event->getKey() === (string) $replacementEvent->getKey()) {
            throw ValidationException::withMessages([
                'replacement_event_id' => __('An event cannot replace itself.'),
            ]);
        }

        if (! $this->isReplacementEventPubliclyReachable($replacementEvent)) {
            throw ValidationException::withMessages([
                'replacement_event_id' => __('The replacement event must be a public approved event with an eligible future schedule.'),
            ]);
        }

        if (($event->owner_type !== $replacementEvent->owner_type)
            || ((string) ($event->owner_id ?? '') !== (string) ($replacementEvent->owner_id ?? ''))) {
            throw ValidationException::withMessages([
                'replacement_event_id' => __('The replacement event must belong to the same owner as the original event.'),
            ]);
        }

        if ($event->hasFinalizedReplacement()) {
            throw ValidationException::withMessages([
                'replacement_event_id' => __('This event already has a finalized replacement link. Link the latest replacement from that chain instead.'),
            ]);
        }

        if ($this->replacementChainContains($replacementEvent, (string) $event->getKey())) {
            throw ValidationException::withMessages([
                'replacement_event_id' => __('This replacement would create a loop. Choose the latest replacement event instead.'),
            ]);
        }
    }

    private function isReplacementEventPubliclyReachable(Event $event): bool
    {
        return $event->isEligibleReplacementTarget();
    }

    private function replacementChainContains(Event $replacementEvent, string $eventId): bool
    {
        /** @var array<string, true> $visited */
        $visited = [];
        $current = $replacementEvent;

        while (! isset($visited[(string) $current->getKey()])) {
            if ((string) $current->getKey() === $eventId) {
                return true;
            }

            $visited[(string) $current->getKey()] = true;

            $nextId = EventChangeAnnouncement::query()
                ->where('event_id', (string) $current->getKey())
                ->whereNotNull('replacement_event_id')
                ->whereNotNull('published_at')
                ->orderByDesc('published_at')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->value('replacement_event_id');
            $nextReplacement = is_string($nextId) && Str::isUuid($nextId)
                ? Event::query()->withoutOwnerScope()->whereKey($nextId)->lockForUpdate()->first()
                : null;

            if (! $nextReplacement instanceof Event) {
                return false;
            }

            $current = $nextReplacement;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function defaultSeverity(Event $event, EventChangeType $type, array $changes): string
    {
        if (in_array($type, [EventChangeType::Cancelled, EventChangeType::RescheduledEarlier], true)) {
            return 'urgent';
        }

        $changedStartsAt = $this->changedStartsAt($event, $changes);
        $currentStartsAt = $event->starts_at;

        if ($changedStartsAt instanceof CarbonInterface) {
            if ($currentStartsAt instanceof CarbonInterface && $changedStartsAt->lessThan($currentStartsAt)) {
                return 'urgent';
            }

            if ($changedStartsAt->isBetween(now(), now()->addHours(24))) {
                return 'urgent';
            }
        }

        $startsAt = $event->starts_at;

        if ($startsAt instanceof CarbonInterface && $startsAt->isBetween(now(), now()->addHours(24))) {
            return 'urgent';
        }

        if (array_intersect(array_keys($changes), ['starts_at', 'ends_at', 'timezone', 'venue_id', 'space_id'])) {
            return 'high';
        }

        return match ($type) {
            EventChangeType::LocationChanged,
            EventChangeType::PersonChanged,
            EventChangeType::TopicChanged,
            EventChangeType::ReferenceChanged,
            EventChangeType::OrganizerChanged,
            EventChangeType::ReplacementLinked,
            EventChangeType::Postponed,
            EventChangeType::RescheduledLater,
            EventChangeType::ScheduleChanged => 'high',
            default => 'info',
        };
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function changedStartsAt(Event $event, array $changes): ?CarbonInterface
    {
        if (! array_key_exists('starts_at', $changes) || blank($changes['starts_at'])) {
            return null;
        }

        $value = $changes['starts_at'];

        if ($value instanceof CarbonInterface) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value);
        }

        if (! is_string($value)) {
            return null;
        }

        try {
            return CarbonImmutable::parse(
                $value,
                is_string($event->timezone) && $event->timezone !== '' ? $event->timezone : null,
            );
        } catch (Throwable) {
            return null;
        }
    }

    private function publicMessage(EventChangeType $type, ?string $message, ?Event $replacementEvent): string
    {
        $message = trim((string) $message);

        if ($message !== '') {
            return $message;
        }

        if ($replacementEvent instanceof Event) {
            return __('This event has an important update. Please use the linked replacement event for the latest details.');
        }

        return match ($type) {
            EventChangeType::Cancelled => __('This event has been cancelled.'),
            EventChangeType::Postponed => __('This event has been postponed. The new date is not confirmed yet.'),
            EventChangeType::RescheduledEarlier,
            EventChangeType::RescheduledLater,
            EventChangeType::ScheduleChanged => __('The event schedule has changed. Please check the latest date and time.'),
            EventChangeType::LocationChanged => __('The event location has changed. Please check the latest venue details.'),
            EventChangeType::PersonChanged => __('The event person details have changed.'),
            EventChangeType::TopicChanged => __('The event topic has changed.'),
            EventChangeType::ReferenceChanged => __('The event reference details have changed.'),
            EventChangeType::OrganizerChanged => __('The event organizer details have changed.'),
            EventChangeType::ReplacementLinked => __('A replacement event has been linked. Please use the replacement event for the latest details.'),
            EventChangeType::Other => __('Important event details have been updated.'),
        };
    }

    /**
     * @return list<string>
     */
    private function snapshotRelations(): array
    {
        return [
            'institution:id,name,slug',
            'venue:id,name,slug',
            'primaryLocation.venueSpace:id,name,slug',
            'personKeyPeople.person:id,name,slug',
            'references.parentReference.parentReference',
        ];
    }

    private function spaceName(Event $event): ?string
    {
        $location = $event->primaryLocation;
        if ($location === null) {
            return null;
        }

        $snapshot = trim((string) ($location->space_name_snapshot ?? ''));
        $space = $location->venueSpace;

        return $snapshot !== '' ? $snapshot : ($space instanceof VenueSpace ? $space->name : null);
    }

    /** @return array<string, mixed> */
    private function snapshot(Event $event): array
    {
        return [
            'id' => (string) $event->getKey(),
            'title' => $event->title,
            'slug' => $event->slug,
            'status' => (string) $event->status,
            'starts_at' => $event->starts_at?->toIso8601String(),
            'ends_at' => $event->ends_at?->toIso8601String(),
            'timezone' => $event->timezone,
            'institution' => $event->institution === null ? null : [
                'id' => (string) $event->institution->getKey(),
                'name' => $event->institution->name,
                'slug' => $event->institution->slug,
            ],
            'venue' => $event->venue === null ? null : [
                'id' => (string) $event->venue->getKey(),
                'name' => $event->venue->name,
                'slug' => $event->venue->slug,
            ],
            'space' => $event->primaryLocation?->venueSpace === null ? null : [
                'id' => (string) $event->primaryLocation->venueSpace->getKey(),
                'name' => $this->spaceName($event),
            ],
            'persons' => $event->personKeyPeople
                ->map(static function (Model $keyPerson): array {
                    $person = $keyPerson->getRelationValue('person');

                    return [
                        'id' => $person instanceof Model ? (string) $person->getKey() : null,
                        'name' => $person instanceof Model ? $person->getAttribute('name') : $keyPerson->getAttribute('display_name'),
                        'slug' => $person instanceof Model ? $person->getAttribute('slug') : null,
                    ];
                })
                ->values()
                ->all(),
            'references' => $event->references
                ->map(fn (Model $reference): array => [
                    'id' => (string) $reference->getKey(),
                    'title' => $reference->getAttribute('display_title'),
                    'slug' => $reference->slug,
                ])
                ->values()
                ->all(),
            'links' => [
                'event_url' => $event->event_url,
                'live_url' => $event->live_url,
                'recording_url' => $event->recording_url,
            ],
        ];
    }
}
