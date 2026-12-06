<?php

declare(strict_types=1);

namespace App\Features\Places\Services;

use AIArmada\Events\Features\Venues\Actions\ManageVenueSpaceAction;
use App\Features\Places\Actions\Spaces\SaveSpaceAction;
use App\Features\Places\Api\SpaceWorkflow;
use App\Features\Places\Models\Space;
use Illuminate\Contracts\Auth\Authenticatable;

final readonly class SpaceWorkflowService implements SpaceWorkflow
{
    public function __construct(
        private SaveSpaceAction $saveSpace,
        private ManageVenueSpaceAction $manageVenueSpace,
    ) {}

    public function saveFromAdmin(array $payload, ?Authenticatable $actor, ?string $spaceId = null): string
    {
        $space = $spaceId !== null ? Space::query()->findOrFail($spaceId) : null;

        return (string) $this->saveSpace->handle($actor, $payload, $space)->getKey();
    }

    public function delete(array $spaceIds, ?Authenticatable $actor): int
    {
        return $this->manageVenueSpace->deleteMany($spaceIds, $actor);
    }
}
