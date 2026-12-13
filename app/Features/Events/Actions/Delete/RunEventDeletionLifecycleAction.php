<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Delete;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Engagement\Features\Interactions\Models\Bookmark;
use AIArmada\Engagement\Features\Interactions\Models\Response;
use AIArmada\Events\Features\Catalog\Actions\DeleteCatalogScopeDependents;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ModelResolver;
use App\Features\Events\Api\EventDeletion;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventChangeAnnouncement;
use App\Features\Events\Models\EventSubmission;
use App\Features\Registration\Models\Registration;
use RuntimeException;

final readonly class RunEventDeletionLifecycleAction
{
    public function __construct(
        private EventDeletion $deletion,
        private DeleteCatalogScopeDependents $cascade,
    ) {}

    public function handle(Event $event): void
    {
        $eventId = (string) $event->getKey();

        OwnerContext::withOwner(null, function () use ($event, $eventId): void {
            $this->deletion->cleanup($eventId);
            $this->cascade->deleteForScope('event', $eventId, $event->getMorphClass());

            $searchDocumentClass = ModelResolver::searchDocumentClass();

            if (EventSubmission::query()->where('event_id', $eventId)->exists()
                || EventChangeAnnouncement::query()->where('event_id', $eventId)->exists()
                || $event->mediaLinks()->exists()
                || Registration::query()->withoutOwnerScope()->where('event_id', $eventId)->exists()
                || Bookmark::query()->withoutOwnerScope()->where('bookmarkable_type', $event->getMorphClass())->where('bookmarkable_id', $eventId)->active()->exists()
                || Response::query()->withoutOwnerScope()->where('respondable_type', $event->getMorphClass())->where('respondable_id', $eventId)->where('response_type', 'going')->exists()
                || $searchDocumentClass::query()->withoutGlobalScope(EventWriteGuard::OWNER_SCOPE)->where('event_id', $eventId)->exists()) {
                throw new RuntimeException('Event dependents remained after deletion cascade.');
            }
        });
    }
}
