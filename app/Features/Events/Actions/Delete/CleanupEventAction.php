<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Delete;

use AIArmada\Events\Features\Registrations\Api\RegistrationDeletionPreflight;
use App\Features\Engagement\Api\EventEngagementDeletion;
use App\Features\Events\Api\EventDeletion;
use App\Features\Events\Api\EventModeration;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use RuntimeException;

final readonly class CleanupEventAction implements EventDeletion
{
    public function __construct(
        private EventEngagementDeletion $engagementDeletion,
        private RegistrationDeletionPreflight $registrationDeletion,
        private EventModeration $eventModeration,
    ) {}

    public function cleanup(string $eventId): void
    {
        (new Event)->getConnection()->transaction(function () use ($eventId): void {
            $event = Event::query()->withoutOwnerScope()->lockForUpdate()->find($eventId);

            if ($event === null) {
                return;
            }

            $this->registrationDeletion->assertEventCanBeDeleted($eventId);

            $this->engagementDeletion->deleteForEvent($eventId, $event->getMorphClass());

            EventSubmission::query()
                ->where('event_id', $eventId)
                ->eachById(static function (EventSubmission $submission): void {
                    if (! $submission->delete()) {
                        throw new RuntimeException('Event submission deletion was vetoed.');
                    }
                });
            $this->eventModeration->deleteReviewsForEvent($eventId);
            $event->changeAnnouncements()->eachById(static function ($announcement): void {
                if (! $announcement->delete()) {
                    throw new RuntimeException('Event change announcement deletion was vetoed.');
                }
            });
            $event->mediaLinks()->eachById(static function ($mediaLink): void {
                if (! $mediaLink->delete()) {
                    throw new RuntimeException('Event media link deletion was vetoed.');
                }
            });

            if (EventSubmission::query()->where('event_id', $eventId)->exists()
                || $event->changeAnnouncements()->exists()
                || $event->mediaLinks()->exists()) {
                throw new RuntimeException('Event dependents remained after deletion cleanup.');
            }
        });
    }
}
