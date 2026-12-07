<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Delete;

use AIArmada\Events\Features\Registrations\Api\RegistrationDeletionPreflight;
use App\Features\Engagement\Api\EventEngagementDeletion;
use App\Features\Events\Api\EventDeletion;
use App\Features\Events\Api\EventModeration;
use App\Features\Events\Models\EventSubmission;
use App\Features\Events\Support\EventModel;

final readonly class CleanupEventAction implements EventDeletion
{
    public function __construct(
        private EventEngagementDeletion $engagementDeletion,
        private RegistrationDeletionPreflight $registrationDeletion,
        private EventModeration $eventModeration,
    ) {}

    public function cleanup(string $eventId): void
    {
        $event = EventModel::query('event')->withoutOwnerScope()->find($eventId);

        if ($event === null) {
            return;
        }

        $this->registrationDeletion->assertEventCanBeDeleted($eventId);

        $this->engagementDeletion->deleteForEvent($eventId, $event->getMorphClass());

        EventSubmission::query()
            ->where('event_id', $eventId)
            ->eachById(static function (EventSubmission $submission): void {
                $submission->delete();
            });
        $this->eventModeration->deleteReviewsForEvent($eventId);
        $event->changeAnnouncements()->eachById(static function ($announcement): void {
            $announcement->delete();
        });
        $event->mediaLinks()->eachById(static function ($mediaLink): void {
            $mediaLink->delete();
        });
    }
}
