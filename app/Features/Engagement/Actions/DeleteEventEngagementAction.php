<?php

declare(strict_types=1);

namespace App\Features\Engagement\Actions;

use AIArmada\Engagement\Enums\BookmarkStatus;
use AIArmada\Engagement\Features\Interactions\Actions\DeleteSubjectEngagementAction;
use App\Features\Engagement\Api\EventEngagementDeletion;
use App\Platform\Models\MorphModelResolver;
use InvalidArgumentException;

final readonly class DeleteEventEngagementAction implements EventEngagementDeletion
{
    public function __construct(
        private DeleteSubjectEngagementAction $deletion,
    ) {}

    public function deleteForEvent(string $eventId, string $eventMorphType): void
    {
        if ($eventMorphType !== 'event') {
            throw new InvalidArgumentException('Event engagement deletion requires an event.');
        }

        $event = MorphModelResolver::resolve($eventMorphType)::query()->whereKey($eventId)->firstOrFail();

        $this->deletion->execute($event, BookmarkStatus::Active, 'going');
    }
}
