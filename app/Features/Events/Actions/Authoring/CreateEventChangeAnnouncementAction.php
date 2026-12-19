<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Authoring;

use AIArmada\Events\Features\Changes\Actions\CreateEventUpdateAction;
use App\Features\Events\Api\EventAuthoring;

/**
 * Persist a published change announcement through the package EventUpdate model.
 *
 * @phpstan-import-type EventChangeAnnouncementAttributes from EventAuthoring
 */
final readonly class CreateEventChangeAnnouncementAction
{
    public function __construct(private CreateEventUpdateAction $writer) {}

    /**
     * @param  EventChangeAnnouncementAttributes  $attributes
     */
    public function handle(array $attributes): string
    {
        $announcement = $this->writer->handle($attributes);

        return (string) $announcement->getKey();
    }
}
