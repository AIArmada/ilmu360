<?php

declare(strict_types=1);

namespace App\Features\Engagement\Actions;

use AIArmada\Engagement\Enums\BookmarkStatus;
use AIArmada\Engagement\Features\Interactions\Actions\DeleteSubjectEngagementAction;
use App\Features\Engagement\Api\EventEngagementDeletion;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class DeleteEventEngagementAction implements EventEngagementDeletion
{
    public function __construct(
        private DeleteSubjectEngagementAction $deletion,
    ) {}

    public function deleteForEvent(Model $event): void
    {
        if ($event->getMorphClass() !== 'event') {
            throw new InvalidArgumentException('Event engagement deletion requires an event.');
        }

        $this->deletion->execute($event, BookmarkStatus::Active, 'going');
    }
}
